<?php
namespace Tests\Feature\GitHub;

use App\Enums\TeamRole;
use App\GitHub\GitHubClient;
use App\Inventory\Inventory;
use App\Jobs\{CompleteGitHubConnection,MatchOsvComponents,ProcessGitHubWebhook,ScanAsset,SweepRepositories};
use App\Models\{Advisory,Asset,AuditLog,Component,FeedSync,Finding,GitHubConnection,GitHubConnectionAttempt,GitHubRepository,GitHubWebhook,User};
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Gate,Http,Queue};
use Tests\TestCase;

class GitHubTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    private string $directory;
    private string $sha;
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); Http::preventStrayRequests();
        $this->directory=sys_get_temp_dir().'/candler-github-'.bin2hex(random_bytes(6)); mkdir($this->directory);
        $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($key,$pem);
        file_put_contents($this->directory.'/app.pem',$pem); chmod($this->directory.'/app.pem',0600);
        config(['candler.github.app_id'=>123,'candler.github.client_id'=>'test-client','candler.github.client_secret'=>'fake-secret',
            'candler.github.private_key_path'=>$this->directory.'/app.pem','candler.github.webhook_secret'=>str_repeat('s',40),'candler.feeds_path'=>$this->directory.'/feeds']);
        $this->owner=User::factory()->withTwoFactor()->create(); $this->actingAs($this->owner);
        $this->sha=str_repeat('a',40);
    }
    protected function tearDown(): void
    {
        (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }
    private function scoped(callable $callback, ?User $owner=null): mixed { return app(TenantContext::class)->run(($owner??$this->owner)->current_team_id,$callback); }
    private function base(): string { return '/'.$this->owner->currentTeam->slug; }
    private function repo(): Asset
    {
        $connection=GitHubConnection::create(['installation_id'=>101,'account_login'=>'acme','app_slug'=>'candler-test','verified_at'=>now()]);
        GitHubRepository::create(['github_connection_id'=>$connection->id,'repository_id'=>501,'full_name'=>'acme/repo','default_branch'=>'main']);
        return Asset::create(['type'=>'github_repo','name'=>'acme/repo','url'=>'https://github.com/acme/repo','github_connection_id'=>$connection->id,'github_installation_id'=>101,'github_repo_id'=>501,'github_repo_full_name'=>'acme/repo','default_branch'=>'main']);
    }
    private function kev(): void { FeedSync::create(['source'=>'kev','mode'=>'cache','status'=>'success','started_at'=>now(),'finished_at'=>now(),'data_as_of'=>now()]); }
    private function lock(string $version): string { return json_encode(['lockfileVersion'=>3,'packages'=>[''=>['name'=>'test'],'node_modules/lodash'=>['version'=>$version]]]); }
    private function api(?string $composer, ?string $npm, bool $breakOsv=false): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory); Http::preventStrayRequests();
        Http::fake(function ($request) use ($composer,$npm,$breakOsv) {
            $path=parse_url($request->url(),PHP_URL_PATH);
            if ($path==='/app/installations/101/access_tokens') return Http::response(['token'=>'ghs_fake_installation','expires_at'=>now()->addHour()->toIso8601String()],201);
            if ($path==='/repos/acme/repo') return Http::response(['id'=>501,'default_branch'=>'main']);
            if (in_array($path,['/repos/acme/repo/commits/main','/repos/acme/repo/commits/'.$this->sha],true)) return Http::response(['sha'=>$this->sha]);
            foreach (['composer.lock'=>$composer,'package-lock.json'=>$npm] as $file=>$content) {
                if ($path==='/repos/acme/repo/contents/'.$file) return $content===null ? Http::response(['message'=>'Not Found'],404) : Http::response(['type'=>'file','path'=>$file,'size'=>strlen($content),'encoding'=>'base64','content'=>base64_encode($content)]);
            }
            if ($path==='/v1/querybatch') {
                if ($breakOsv) return Http::response([],503);
                return Http::response(['results'=>array_map(fn ($q)=>$q['version']==='4.17.20' ? ['vulns'=>[['id'=>'OSV-TEST','modified'=>'2026-10-01T00:00:00Z']]] : [],$request['queries'])]);
            }
            if ($path==='/v1/vulns/OSV-TEST') return Http::response(['id'=>'OSV-TEST','modified'=>'2026-10-01T00:00:00Z','summary'=>'Test lodash vulnerability','aliases'=>['CVE-2020-10000'],'affected'=>[],'database_specific'=>['severity'=>'HIGH']]);
            return Http::response(['message'=>'Unexpected test request'],500);
        });
    }
    private function scan(Asset $asset): void
    {
        app()->call([new ScanAsset($asset->team_id,$asset->id),'handle']);
        $fresh=$asset->fresh();
        if ($fresh->last_scan_status==='pending') app()->call([new MatchOsvComponents($asset->team_id,$asset->id,$fresh->inventory_revision),'handle']);
    }
    private function webhook(string $event, array $payload, string $delivery='delivery-one')
    {
        $body=json_encode($payload);
        return $this->call('POST','/api/webhooks/github',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_X_GITHUB_EVENT'=>$event,'HTTP_X_GITHUB_DELIVERY'=>$delivery,'HTTP_X_HUB_SIGNATURE_256'=>'sha256='.hash_hmac('sha256',$body,str_repeat('s',40))],$body);
    }
    private function push(string $path='package-lock.json', string $branch='main'): array
    {
        return ['installation'=>['id'=>101],'repository'=>['id'=>501,'default_branch'=>'main'],'ref'=>'refs/heads/'.$branch,'size'=>1,'commits'=>[['added'=>[],'removed'=>[],'modified'=>[$path]]]];
    }

    public function test_connect_accepts_an_inline_signing_key_without_a_server_file(): void
    {
        $pem = file_get_contents($this->directory.'/app.pem');
        config(['candler.github.private_key' => $pem, 'candler.github.private_key_path' => null]);

        $response = $this->post($this->base().'/github/connect');

        $response->assertRedirect();
        $this->assertSame('github.com', parse_url($response->headers->get('Location'), PHP_URL_HOST));
        $this->assertDatabaseCount('github_connection_attempts', 1);
        Http::assertNothingSent();
    }

    public function test_repository_import_matches_and_upgrade_resolves_without_duplicate_findings(): void
    {
        $this->kev(); $this->api(null,$this->lock('4.17.20'));
        $this->scoped(function () {
            $asset=$this->repo(); app(Inventory::class)->locked($asset->id,fn ($a)=>app(Inventory::class)->pending($a));
            $this->scan($asset); $this->assertSame(1,Finding::count());
            $component=Component::first(); $this->assertSame('matched',$component->check_status);
            $this->assertSame('success',$asset->fresh()->last_scan_status); $this->assertSame($this->sha,$asset->fresh()->github_head_sha);
            $this->scan($asset); $this->assertSame(1,Finding::count());
            $this->api(null,$this->lock('4.17.21')); $this->scan($asset);
            $this->assertSame($component->id,Component::first()->id); $this->assertSame('clean',$component->fresh()->check_status);
            $this->assertSame('resolved',Finding::first()->status); $this->assertSame(1,Finding::count());
        });
        Http::assertSent(fn ($r)=>str_ends_with(parse_url($r->url(),PHP_URL_PATH),'/access_tokens') && $r['repository_ids']===[501] && $r['permissions']===['contents'=>'read','metadata'=>'read']);
    }
    public function test_missing_lockfiles_never_become_clean_and_resolve_only_after_confirmed_absence(): void
    {
        $this->kev(); $this->api(null,$this->lock('4.17.20'));
        $this->scoped(function () {
            $asset=$this->repo(); $this->scan($asset);
            $this->api(null,null); $this->scan($asset);
            $this->assertSame('not_checked',$asset->fresh()->last_scan_status); $this->assertSame('no lockfile',$asset->fresh()->last_scan_reason);
            $this->assertSame(0,$asset->activeComponents()->count()); $this->assertSame('resolved',Finding::first()->status);
        });
    }
    public function test_one_malformed_lockfile_preserves_both_existing_ecosystems(): void
    {
        $this->kev(); $this->api(null,$this->lock('4.17.20'));
        $this->scoped(function () {
            $asset=$this->repo(); $this->scan($asset); $old=Component::first()->id;
            $this->api('{broken',$this->lock('4.17.21')); $this->scan($asset);
            $this->assertSame('error',$asset->fresh()->last_scan_status); $this->assertSame(1,Component::count());
            $this->assertSame('4.17.20',Component::findOrFail($old)->version);
            $this->assertSame('open',Finding::first()->status); $this->assertNull(Finding::first()->affects_current_version);
            $this->assertStringContainsString('composer.lock', $asset->fresh()->last_scan_error);
        });
    }
    public function test_osv_failure_preserves_findings_and_never_marks_clean(): void
    {
        $this->kev(); $this->api(null,$this->lock('4.17.20'));
        $this->scoped(function () {
            $asset=$this->repo(); $this->scan($asset); $this->api(null,$this->lock('4.17.21'),true); $this->scan($asset);
            $this->assertSame('open',Finding::first()->status); $this->assertNull(Finding::first()->affects_current_version);
            $this->assertSame('error',$asset->fresh()->last_scan_status); $this->assertSame(1,$asset->counts()['not_checked']);
        });
    }
    public function test_all_unmatchable_dependencies_count_as_not_checked_without_osv_calls(): void
    {
        $this->kev(); $this->api('{"packages":[{"name":"vendor/test","version":"dev-main"}]}',null);
        $this->scoped(function () {
            $asset=$this->repo(); $this->scan($asset);
            $this->assertSame('not_checked',Component::first()->check_status); $this->assertSame(0,$asset->counts()['clean']); $this->assertSame('not_checked',$asset->fresh()->last_scan_status);
        });
        Http::assertNotSent(fn ($r)=>str_contains($r->url(),'api.osv.dev'));
    }
    public function test_signed_default_branch_push_queues_a_scan_once_and_filters_other_pushes(): void
    {
        $asset=$this->scoped(fn ()=>$this->repo());
        $this->webhook('push',$this->push())->assertStatus(202)->assertJson(['status'=>'queued']);
        $receipt=GitHubWebhook::first();
        Queue::assertPushed(ProcessGitHubWebhook::class, fn ($job,$queue) => $job->receiptId === $receipt->id && $queue === 'inventory');
        $this->assertStringNotContainsString('package-lock.json',DB::table('github_webhooks')->value('payload'));
        $queuedJob=Queue::pushed(ProcessGitHubWebhook::class)->sole();
        app()->call([$queuedJob,'handle']); app()->call([$queuedJob,'handle']);
        Queue::assertPushed(ScanAsset::class,1);
        $this->scoped(fn ()=>$this->assertSame('pending',$asset->fresh()->last_scan_status));
        $this->webhook('push',$this->push(),'delivery-one')->assertOk();
        $this->webhook('push',$this->push('README.md'),'delivery-two')->assertStatus(202);
        app()->call([new ProcessGitHubWebhook(GitHubWebhook::latest('id')->value('id')),'handle']);
        $this->webhook('push',$this->push('composer.lock','feature'),'delivery-three')->assertStatus(202);
        app()->call([new ProcessGitHubWebhook(GitHubWebhook::latest('id')->value('id')),'handle']);
        Queue::assertPushed(ScanAsset::class,1);
    }
    public function test_redelivery_recovers_an_existing_pending_receipt_without_rescanning_a_processed_one(): void
    {
        $this->scoped(fn ()=>$this->repo());
        $payload=$this->push();
        $receipt=GitHubWebhook::create(['delivery_id'=>'recover-pending','event'=>'push','payload_hash'=>hash('sha256',json_encode($payload)),
            'payload'=>$payload,'status'=>'pending','received_at'=>now()]);
        $this->webhook('push',$payload,'recover-pending')->assertOk()->assertJson(['status'=>'duplicate']);
        Queue::assertPushed(ProcessGitHubWebhook::class,fn ($job,$queue)=>$job->receiptId===$receipt->id && $queue==='inventory');
        $queuedJob=Queue::pushed(ProcessGitHubWebhook::class)->sole();
        app()->call([$queuedJob,'handle']);
        $this->assertSame('processed',$receipt->fresh()->status);
        Queue::assertPushed(ScanAsset::class,1);
        $this->webhook('push',$payload,'recover-pending')->assertOk();
        Queue::assertPushed(ProcessGitHubWebhook::class,1);
        Queue::assertPushed(ScanAsset::class,1);
        $this->assertSame(1,GitHubWebhook::count());
    }
    public function test_unsigned_or_bad_webhooks_are_rejected_before_storage(): void
    {
        $this->postJson('/api/webhooks/github',$this->push())->assertUnauthorized();
        $this->withHeaders(['X-Hub-Signature-256'=>'sha256='.str_repeat('a',64)])->postJson('/api/webhooks/github',$this->push())->assertUnauthorized();
        $this->assertSame(0,GitHubWebhook::count()); Queue::assertNothingPushed();
    }
    public function test_installation_removal_keeps_prior_findings_and_invalidates_checks(): void
    {
        $this->kev(); $this->api(null,$this->lock('4.17.20'));
        $asset=$this->scoped(function () { $a=$this->repo(); $this->scan($a); return $a; });
        $this->webhook('installation_repositories',['installation'=>['id'=>101],'repositories_removed'=>[['id'=>501]]])->assertStatus(202);
        app()->call([new ProcessGitHubWebhook(GitHubWebhook::value('id')),'handle']);
        $this->scoped(function () use ($asset) {
            $this->assertSame('error',$asset->fresh()->last_scan_status); $this->assertSame('open',Finding::first()->status);
            $this->assertNull(Finding::first()->affects_current_version); $this->assertFalse(GitHubRepository::first()->available);
        });
    }
    public function test_oauth_uses_pkce_and_state_encrypts_the_code_and_rejects_replay(): void
    {
        $response=$this->post($this->base().'/github/connect')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'),PHP_URL_QUERY),$query);
        $this->assertSame('S256',$query['code_challenge_method']);
        $attempt=$this->scoped(fn ()=>GitHubConnectionAttempt::first());
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256',$attempt->verifier,true)),'+/','-_'),'='),$query['code_challenge']);
        $this->get('/github/callback?'.http_build_query(['state'=>$query['state'],'code'=>'fake-code']))->assertRedirect();
        $this->scoped(function () use ($attempt) {
            $this->assertSame('pending',$attempt->fresh()->status); $this->assertSame('fake-code',$attempt->fresh()->code);
            $this->assertArrayNotHasKey('code',$attempt->fresh()->toArray());
        });
        $this->assertStringNotContainsString('fake-code',DB::table('github_connection_attempts')->value('code'));
        $this->get('/github/callback?'.http_build_query(['state'=>$query['state'],'code'=>'fake-code']))->assertForbidden();
        Queue::assertPushed(CompleteGitHubConnection::class,1);
    }
    public function test_callback_installation_id_is_never_used_as_proof(): void
    {
        $this->get('/github/setup?installation_id=999999')->assertRedirect();
        $this->scoped(fn ()=>$this->assertSame(0,GitHubConnection::count()));
        $this->get('/github/callback?state='.str_repeat('a',64).'&code=fake')->assertForbidden();
        Http::assertNothingSent();
    }
    public function test_user_proof_is_required_before_repositories_become_choices_and_codes_are_cleared(): void
    {
        Http::fake([
            'https://api.github.com/app'=>Http::response(['id'=>123,'slug'=>'candler-test','permissions'=>['contents'=>'read','metadata'=>'read']]),
            'https://github.com/login/oauth/access_token'=>Http::response(['access_token'=>'ghu_fake_user']),
            'https://api.github.com/user/installations/101/repositories*'=>Http::response(['total_count'=>1,'repositories'=>[['id'=>501,'full_name'=>'acme/repo','default_branch'=>'main']]]),
            'https://api.github.com/user/installations*'=>Http::response(['total_count'=>1,'installations'=>[['id'=>101,'app_id'=>123,'account'=>['login'=>'acme'],'permissions'=>['contents'=>'read','metadata'=>'read']]]]),
        ]);
        $attempt=$this->scoped(fn ()=>GitHubConnectionAttempt::create(['user_id'=>$this->owner->id,'state_hash'=>str_repeat('a',64),'code'=>'fake-code','verifier'=>'fake-verifier','status'=>'pending','expires_at'=>now()->addMinutes(10)]));
        app()->call([new CompleteGitHubConnection($attempt->team_id,$attempt->id),'handle']);
        $this->scoped(function () use ($attempt) {
            $this->assertSame('complete',$attempt->fresh()->status); $this->assertNull($attempt->fresh()->code); $this->assertNull($attempt->fresh()->verifier);
            $this->assertSame('acme/repo',GitHubRepository::first()->full_name); $this->assertSame(101,GitHubConnection::first()->installation_id);
        });
        Http::assertSent(fn ($r)=>str_contains($r->url(),'/user/installations/101/repositories') && $r->hasHeader('Authorization','Bearer ghu_fake_user'));
        $this->assertDatabaseHas('audit_log',['action'=>'github.connected','user_id'=>$this->owner->id]);
    }
    public function test_github_models_are_scoped_and_policies_reject_another_team(): void
    {
        $records=$this->scoped(function () {
            $this->repo(); $attempt=GitHubConnectionAttempt::create(['user_id'=>$this->owner->id,'state_hash'=>str_repeat('b',64),'expires_at'=>now()->addMinutes(10)]);
            return [GitHubConnection::first(),GitHubRepository::first(),$attempt];
        });
        $outsider=User::factory()->withTwoFactor()->create();
        foreach ($records as $record) {
            $this->assertSame(0,$record::count());
            $this->scoped(function () use ($record,$outsider) {
                $this->assertNull($record::find($record->id)); $this->assertFalse(Gate::forUser($outsider)->allows('view',$record));
            },$outsider);
            $this->scoped(fn ()=>$this->assertTrue(Gate::forUser($this->owner)->allows('view',$record)));
        }
    }
    public function test_http_repo_picker_and_viewer_and_member_permissions(): void
    {
        $this->scoped(fn ()=>$this->repo());
        $this->get($this->base().'/github')->assertOk()->assertSee('acme/repo');
        $repoId=$this->scoped(fn ()=>GitHubRepository::value('id'));
        $viewer=User::factory()->withTwoFactor()->create();
        $this->owner->currentTeam->members()->attach($viewer,['role'=>TeamRole::Viewer->value]);
        $this->actingAs($viewer); $this->get($this->base().'/github')->assertForbidden();
        $this->post($this->base().'/github/connect')->assertForbidden();
        $this->post($this->base().'/github/import',['repository_id'=>$repoId])->assertForbidden();
        $this->owner->currentTeam->members()->updateExistingPivot($viewer,['role'=>TeamRole::Member->value]);
        $viewer->unsetRelation('teams'); $this->actingAs($viewer->fresh());
        $this->post($this->base().'/github/import',['repository_id'=>$repoId])->assertRedirect();
    }
    public function test_daily_sweep_queues_each_team_with_the_correct_scope(): void
    {
        $a=$this->scoped(fn ()=>$this->repo()); $other=User::factory()->withTwoFactor()->create();
        $b=$this->scoped(fn ()=>$this->repo(),$other);
        app()->call([new SweepRepositories,'handle']);
        foreach ([$a,$b] as $asset) Queue::assertPushed(ScanAsset::class,fn ($job)=>$job->teamId===$asset->team_id && $job->assetId===$asset->id);
        $this->assertNull(app(TenantContext::class)->id());
    }
    public function test_app_jwt_has_a_real_valid_rsa_signature_and_short_lifetime(): void
    {
        $jwt=app(GitHubClient::class)->jwt(); [$header,$claims,$signature]=explode('.',$jwt);
        $decode=fn ($v)=>base64_decode(strtr($v,'-_','+/'));
        $payload=json_decode($decode($claims),true); $this->assertSame('test-client',$payload['iss']);
        $this->assertLessThanOrEqual(time()+600,$payload['exp']); $this->assertLessThan(time(),$payload['iat']);
        $key=openssl_pkey_get_private(file_get_contents($this->directory.'/app.pem')); $public=openssl_pkey_get_details($key)['key'];
        $this->assertSame(1,openssl_verify($header.'.'.$claims,$decode($signature),$public,OPENSSL_ALGO_SHA256));
    }
    public function test_missing_files_with_revoked_contents_access_never_wipe_inventory(): void
    {
        $this->kev(); $this->api(null,$this->lock('4.17.20'));
        $this->scoped(function () {
            $asset=$this->repo(); $this->scan($asset);
            Http::swap(new \Illuminate\Http\Client\Factory); Http::preventStrayRequests();
            Http::fake(function ($request) {
                $path=parse_url($request->url(),PHP_URL_PATH);
                return match ($path) {
                    '/app/installations/101/access_tokens'=>Http::response(['token'=>'ghs_fake'],201),
                    '/repos/acme/repo'=>Http::response(['id'=>501,'default_branch'=>'main']),
                    '/repos/acme/repo/commits/main'=>Http::response(['sha'=>$this->sha]),
                    default=>Http::response(['message'=>'Not Found'],404),
                };
            });
            $this->scan($asset);
            $this->assertSame('error',$asset->fresh()->last_scan_status);
            $this->assertSame(1,$asset->activeComponents()->count()); $this->assertSame('open',Finding::first()->status);
        });
    }
    public function test_both_lockfiles_use_the_same_immutable_commit(): void
    {
        $this->kev(); $this->api('{"packages":[]}',$this->lock('4.17.20'));
        $this->scoped(function () { $asset=$this->repo(); $this->scan($asset); });
        foreach (['composer.lock','package-lock.json'] as $file) Http::assertSent(fn ($r)=>str_contains($r->url(),'/contents/'.$file) && $r['ref']===$this->sha);
    }
    public function test_disconnect_keeps_findings_and_stale_osv_work_cannot_restore_clean_counts(): void
    {
        $this->kev(); $this->api(null,$this->lock('4.17.20'));
        [$asset,$connection]=$this->scoped(function () { $a=$this->repo(); $this->scan($a); return [$a,GitHubConnection::first()]; });
        $revision=$this->scoped(fn ()=>$asset->fresh()->inventory_revision);
        $this->delete($this->base().'/github/'.$connection->id)->assertRedirect();
        app()->call([new MatchOsvComponents($asset->team_id,$asset->id,$revision),'handle']);
        $this->scoped(function () use ($asset) {
            $this->assertSame('not_checked',$asset->fresh()->last_scan_status); $this->assertSame('open',Finding::first()->status);
            $this->assertNull(Finding::first()->affects_current_version); $this->assertSame(1,$asset->counts()['not_checked']);
        });
        $this->assertDatabaseHas('audit_log',['action'=>'github.disconnected','user_id'=>$this->owner->id]);
    }
    public function test_revoked_team_permission_stops_an_authorization_job_before_network(): void
    {
        $attempt=$this->scoped(fn ()=>GitHubConnectionAttempt::create(['user_id'=>$this->owner->id,'state_hash'=>str_repeat('c',64),'code'=>'secret-code','verifier'=>'secret-verifier','status'=>'pending','expires_at'=>now()->addMinutes(10)]));
        $this->owner->currentTeam->members()->updateExistingPivot($this->owner,['role'=>TeamRole::Viewer->value]);
        app()->call([new CompleteGitHubConnection($attempt->team_id,$attempt->id),'handle']);
        $this->scoped(function () use ($attempt) {
            $this->assertSame('error',$attempt->fresh()->status); $this->assertNull($attempt->fresh()->code); $this->assertNull($attempt->fresh()->verifier);
        });
        Http::assertNothingSent();
    }
    public function test_truncated_pushes_queue_a_conservative_rescan_and_new_repos_need_user_proof(): void
    {
        $this->scoped(fn ()=>$this->repo());
        $payload=$this->push('README.md'); $payload['size']=5000;
        $this->webhook('push',$payload)->assertStatus(202);
        app()->call([new ProcessGitHubWebhook(GitHubWebhook::value('id')),'handle']);
        Queue::assertPushed(ScanAsset::class,1);
        $this->webhook('installation_repositories',['installation'=>['id'=>101],'repositories_added'=>[['id'=>999,'full_name'=>'private/unknown']]],'added')->assertStatus(202);
        app()->call([new ProcessGitHubWebhook(GitHubWebhook::latest('id')->value('id')),'handle']);
        $this->scoped(fn ()=>$this->assertSame(['acme/repo'],GitHubRepository::pluck('full_name')->all())); Http::assertNothingSent();
    }
    public function test_picker_rejects_a_repository_from_another_team(): void
    {
        $other=User::factory()->withTwoFactor()->create();
        $id=$this->scoped(function () { $this->repo(); return GitHubRepository::value('id'); },$other);
        $this->post($this->base().'/github/import',['repository_id'=>$id])->assertNotFound();
        $this->scoped(fn ()=>$this->assertSame(0,Asset::count()));
    }
    public function test_repository_parent_foreign_key_rejects_a_different_team(): void
    {
        $connection=$this->scoped(function () { $this->repo(); return GitHubConnection::first(); });
        $other=User::factory()->withTwoFactor()->create();
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->scoped(fn ()=>GitHubRepository::create(['github_connection_id'=>$connection->id,'repository_id'=>999,'full_name'=>'evil/repo','default_branch'=>'main']),$other);
    }

    public function test_raw_api_fallback_stays_on_github_and_keeps_the_commit_reference(): void
    {
        $body=$this->lock('4.17.20');
        Http::fake(function ($request) use ($body) {
            $this->assertSame('api.github.com',parse_url($request->url(),PHP_URL_HOST));
            $this->assertSame($this->sha,$request['ref']);
            if ($request->hasHeader('Accept','application/vnd.github.raw+json')) return Http::response($body,200,['Content-Type'=>'text/plain']);
            return Http::response(['type'=>'file','path'=>'package-lock.json','size'=>strlen($body),'encoding'=>'none','content'=>'','download_url'=>'https://untrusted.example/secret']);
        });
        $actual=app(GitHubClient::class)->file('acme/repo',$this->sha,'package-lock.json','ghs_fake');
        $this->assertSame($body,$actual); Http::assertSentCount(2);
    }
    public function test_overprivileged_app_is_rejected_before_any_repository_import(): void
    {
        Http::fake(['https://api.github.com/app'=>Http::response(['id'=>123,'slug'=>'candler-test','permissions'=>['contents'=>'write','metadata'=>'read']])]);
        $attempt=$this->scoped(fn ()=>GitHubConnectionAttempt::create(['user_id'=>$this->owner->id,'state_hash'=>str_repeat('d',64),'code'=>'fake-code','verifier'=>'fake-verifier','status'=>'pending','expires_at'=>now()->addMinutes(10)]));
        app()->call([new CompleteGitHubConnection($attempt->team_id,$attempt->id),'handle']);
        $this->scoped(function () use ($attempt) { $this->assertSame('error',$attempt->fresh()->status); $this->assertSame(0,GitHubConnection::count()); });
        Http::assertSentCount(1);
    }
    public function test_delivery_id_cannot_be_reused_for_a_different_payload(): void
    {
        $this->webhook('push',$this->push())->assertStatus(202);
        $this->webhook('push',$this->push('composer.lock'))->assertStatus(409);
        $this->assertSame(1,GitHubWebhook::count());
    }
    public function test_oauth_values_and_new_github_token_formats_are_redacted(): void
    {
        $processor=new \App\Logging\RedactSecrets;
        $record=new \Monolog\LogRecord(new \DateTimeImmutable,'test',\Monolog\Level::Warning,
            'https://example.test/github/callback?code=secret-code&state=secret-state ghs_1234_abc.def.ghi ghr_refresh',
            ['code'=>'secret-code','state'=>'secret-state','verifier'=>'secret-verifier']);
        $safe=$processor($record);
        foreach (['secret-code','secret-state','secret-verifier','abc.def.ghi','ghr_refresh'] as $secret) $this->assertStringNotContainsString($secret,$safe->message.json_encode($safe->context));
    }

    public function test_an_empty_repository_is_not_checked_without_guessing_from_its_size(): void
    {
        Http::fake(function ($request) {
            $path=parse_url($request->url(),PHP_URL_PATH);
            return match ($path) {
                '/app/installations/101/access_tokens'=>Http::response(['token'=>'ghs_fake'],201),
                '/repos/acme/repo'=>Http::response(['id'=>501,'default_branch'=>'main','size'=>0]),
                '/repos/acme/repo/commits/main'=>Http::response([],409),
                '/repos/acme/repo/branches'=>Http::response([]),
                default=>Http::response([],500),
            };
        });
        $this->scoped(function () {
            $asset=$this->repo(); $this->scan($asset);
            $this->assertSame('not_checked',$asset->fresh()->last_scan_status);
            $this->assertSame('no lockfile',$asset->fresh()->last_scan_reason); $this->assertSame(0,Component::count());
        });
    }

    public function test_callback_address_is_identical_across_browser_host_and_queue_context(): void
    {
        config(['app.url'=>'http://candler-prototype.test']);
        $response=$this->post('http://alternate-local-host.test'.$this->base().'/github/connect')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'),PHP_URL_QUERY),$query);
        $expected='http://candler-prototype.test/github/callback';
        $this->assertSame($expected,$query['redirect_uri']);
        Http::fake(['https://github.com/login/oauth/access_token'=>Http::response(['access_token'=>'ghu_test'])]);
        $this->assertSame('ghu_test',app(GitHubClient::class)->userToken('fake-code','fake-verifier'));
        Http::assertSent(fn ($request)=>$request['redirect_uri']===$query['redirect_uri']);
    }
    public function test_authorization_errors_are_specific_and_never_echo_response_secrets(): void
    {
        Http::fake(['https://github.com/login/oauth/access_token'=>Http::response(['error'=>'redirect_uri_mismatch','error_description'=>'secret-provider-description'])]);
        try { app(GitHubClient::class)->userToken('fake-code','fake-verifier'); $this->fail('Rejected approval should fail'); }
        catch (\RuntimeException $error) {
            $this->assertStringContainsString('return address',$error->getMessage());
            $this->assertStringNotContainsString('secret-provider-description',$error->getMessage());
        }
    }

}
