<?php
namespace Tests\Feature\Dependabot;

use App\Dependabot\DependabotClient;
use App\GitHub\GitHubClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DependabotClientTest extends TestCase
{
    public function test_optional_permission_keeps_existing_v1_permissions_read_only(): void
    {
        config(['candler.dependabot.enabled'=>true]);
        app(GitHubClient::class)->permissions(['contents'=>'read','metadata'=>'read']);
        app(GitHubClient::class)->permissions(['contents'=>'read','metadata'=>'read','vulnerability_alerts'=>'read']);
        $this->expectException(\RuntimeException::class);
        app(GitHubClient::class)->permissions(['contents'=>'read','vulnerability_alerts'=>'write']);
    }
    public function test_alert_list_follows_same_origin_pages_and_requests_all_states(): void
    {
        Http::preventStrayRequests();
        Http::fakeSequence()->push([['number'=>1]],200,['Link'=>'<https://api.github.com/repos/acme/repo/dependabot/alerts?after=cursor&per_page=100>; rel="next"'])
            ->push([['number'=>2]],200);
        $rows=app(DependabotClient::class)->alerts('acme/repo','test-token');
        $this->assertSame([1,2],array_column($rows,'number'));
        Http::assertSent(fn ($r)=>$r['state']==='open,fixed,dismissed,auto_dismissed');
        Http::assertSentCount(2);
    }
    public function test_foreign_pagination_never_receives_the_token(): void
    {
        Http::preventStrayRequests();
        Http::fakeSequence()->push([],200,['Link'=>'<https://evil.example/steal>; rel="next"']);
        try { app(DependabotClient::class)->alerts('acme/repo','test-token'); $this->fail('Expected rejection'); }
        catch (\RuntimeException) { Http::assertSentCount(1); }
    }
    public function test_invalid_list_is_not_a_successful_empty_snapshot(): void
    {
        Http::fake(['*'=>Http::response(['message'=>'not a list'])]);
        $this->expectException(\RuntimeException::class);
        app(DependabotClient::class)->alerts('acme/repo','test-token');
    }
    public function test_failed_later_page_does_not_return_earlier_partial_results(): void
    {
        Http::fakeSequence()->push([['number'=>1]],200,['Link'=>'<https://api.github.com/repos/acme/repo/dependabot/alerts?after=cursor>; rel="next"'])
            ->push(['message'=>'private provider body'],403);
        $this->expectException(\App\GitHub\GitHubApiException::class);
        app(DependabotClient::class)->alerts('acme/repo','test-token');
    }
    public function test_provider_cannot_narrow_the_state_filter_during_pagination(): void
    {
        Http::fakeSequence()->push([],200,['Link'=>'<https://api.github.com/repos/acme/repo/dependabot/alerts?after=cursor&state=open>; rel="next"']);
        $this->expectException(\RuntimeException::class);
        app(DependabotClient::class)->alerts('acme/repo','test-token');
    }
    public function test_disabled_feature_preserves_v1_authorization_but_requests_no_dependabot_token(): void
    {
        config(['candler.dependabot.enabled'=>false]);
        Http::preventStrayRequests();
        try { app(DependabotClient::class)->token(101,501); $this->fail('Token must be blocked'); }
        catch (\RuntimeException) { Http::assertNothingSent(); }
        app(GitHubClient::class)->permissions(['contents'=>'read','vulnerability_alerts'=>'read']);
        $this->addToAssertionCount(1);
    }
    public function test_v1_and_dependabot_tokens_request_separate_repository_scoped_read_permissions(): void
    {
        config(['candler.dependabot.enabled'=>true]);
        Http::fake(['*'=>Http::response(['token'=>'test-token'],201)]);
        $v1=\Mockery::mock(GitHubClient::class)->makePartial(); $v1->shouldReceive('jwt')->andReturn('test-jwt');
        $preview=\Mockery::mock(DependabotClient::class)->makePartial(); $preview->shouldReceive('jwt')->andReturn('test-jwt');
        $v1->installationToken(101,501); $preview->token(101,501);
        Http::assertSent(fn ($r)=>$r['repository_ids']===[501] && $r['permissions']===['contents'=>'read','metadata'=>'read']);
        Http::assertSent(fn ($r)=>$r['repository_ids']===[501] && $r['permissions']===['vulnerability_alerts'=>'read','metadata'=>'read']);
        Http::assertSentCount(2);
    }
    public function test_dependabot_token_uses_githubs_documented_vulnerability_alerts_permission(): void
    {
        config(['candler.dependabot.enabled'=>true]);
        Http::fake(function ($request) {
            return $request['permissions']===['vulnerability_alerts'=>'read','metadata'=>'read']
                ? Http::response(['token'=>'test-token'],201)
                : Http::response(['message'=>'Invalid permission for this endpoint'],422);
        });
        $client=\Mockery::mock(DependabotClient::class)->makePartial(); $client->shouldReceive('jwt')->andReturn('test-jwt');
        $this->assertSame('test-token',$client->token(101,501));
        app(GitHubClient::class)->permissions(['contents'=>'read','metadata'=>'read','vulnerability_alerts'=>'read']);
    }
    public function test_unrelated_code_scanning_permission_is_not_accepted_as_dependabot_access(): void
    {
        $this->expectException(\RuntimeException::class);
        app(GitHubClient::class)->permissions(['contents'=>'read','security_events'=>'read']);
    }
}
