<?php
namespace Tests\Feature\Alerts;

use App\Alerts\{AlertDelivery,AlertMessage,AlertPlanner,WebhookDestination};
use App\Enums\TeamRole;
use App\Jobs\{DispatchAlerts,RecoverAlerts,SendDigests};
use App\Mail\CandlerAlertMail;
use App\Models\{Advisory,AlertChannel,AlertRule,Asset,Component,DigestRun,Finding,FindingEvent,NotificationLog,User};
use App\Notifications\CandlerAlert;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Gate,Http,Mail,Notification,Queue};
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AlertsTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    private string $slack='https://hooks.slack.com/services/TEST/CHANNEL/secret';
    private string $teams='https://prod-1.westus.logic.azure.com/workflows/abc123/triggers/manual/paths/invoke?sig=secret';
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); Notification::fake(); Mail::fake(); Http::preventStrayRequests();
        $this->owner=User::factory()->withTwoFactor()->create(); $this->actingAs($this->owner);
    }
    private function scoped(callable $callback,?User $user=null): mixed { return app(TenantContext::class)->run(($user??$this->owner)->current_team_id,$callback); }
    private function channel(string $type='slack'): AlertChannel
    {
        return AlertChannel::create(['name'=>ucfirst($type),'type'=>$type,'config'=>$type==='email'?['recipient_ids'=>[]]:['webhook_url'=>$type==='slack'?$this->slack:$this->teams]]);
    }
    private function finding(string $severity='High',bool $kev=false): Finding
    {
        $asset=Asset::create(['name'=>'Test asset','type'=>'wordpress_site','url'=>'https://example.test']);
        $component=Component::create(['asset_id'=>$asset->id,'ecosystem'=>'wp-plugin','name'=>'test-plugin','version'=>'1.0','check_status'=>'matched']);
        $advisory=Advisory::create(['source'=>'wordfence','source_id'=>bin2hex(random_bytes(8)),'title'=>'Test vulnerability','cve_ids'=>['CVE-2020-10000'],'severity'=>$severity,'raw'=>[],'last_ingested_at'=>now()]);
        return Finding::create(['component_id'=>$component->id,'advisory_id'=>$advisory->id,'status'=>'open','kev'=>$kev,'affects_current_version'=>true,'detected_version'=>'1.0','matched_ranges'=>[],'first_seen_at'=>now(),'last_seen_at'=>now()]);
    }
    private function event(Finding $finding,string $kind='detected'): FindingEvent
    {
        return FindingEvent::create(['finding_id'=>$finding->id,'event'=>$kind,'details'=>[],'created_at'=>now()]);
    }
    private function plan(FindingEvent $event): void { app(AlertPlanner::class)->plan($event->id); }
    private function send(NotificationLog $log,string $type='slack'): void { app(AlertDelivery::class)->send($log->team_id,[$log->id],$type); }
    private function rule(array $data=[]): AlertRule { return AlertRule::create($data+['min_severity'=>'High','mode'=>'immediate','digest_hour'=>9,'timezone'=>'UTC']); }

    public function test_real_finding_messages_include_complete_source_credits_in_all_three_channels(): void
    {
        $this->scoped(function () {
            $this->channel(); $this->rule(); $finding=$this->finding();
            $sourceUrl='https://www.wordfence.com/threat-intel/vulnerabilities/id/0004db27-9ea6-4387-ab1d-b95558784ed9';
            $finding->advisory->update(['raw'=>['references'=>[$sourceUrl], 'copyrights'=>[
                'defiant'=>['notice'=>'Copyright Defiant fixture', 'license'=>'Defiant full license fixture: include every clause.', 'license_url'=>'https://www.wordfence.com/wordfence-intelligence-terms-and-conditions/'],
                'mitre'=>['notice'=>'Copyright MITRE fixture', 'license'=>'MITRE full license fixture: preserve this text.', 'license_url'=>'https://www.cve.org/Legal/TermsOfUse'],
            ]]]);
            $this->plan($this->event($finding));
            $builder=app(AlertMessage::class); $message=$builder->build(NotificationLog::all()->all());
            $slack=$builder->slack($message); $teams=$builder->teams($message);
            $html=(new CandlerAlertMail($message,'test-key'))->render();
            foreach (['Copyright Defiant fixture','Defiant full license fixture: include every clause.','Copyright MITRE fixture','MITRE full license fixture: preserve this text.',$sourceUrl,'https://www.cve.org/Legal/TermsOfUse'] as $expected) {
                $this->assertStringContainsString($expected,$html);
                $this->assertStringContainsString($expected,json_encode($slack,JSON_UNESCAPED_SLASHES));
                $this->assertStringContainsString($expected,json_encode($teams,JSON_UNESCAPED_SLASHES));
            }
            $this->assertSame($sourceUrl,$slack['blocks'][4]['elements'][1]['url']);
            $this->assertSame($sourceUrl,$teams['attachments'][0]['content']['body'][4]['actions'][1]['url']);
            Http::assertNothingSent();
        });
    }

    public function test_source_notices_cannot_inject_slack_mentions_or_teams_markdown_links(): void
    {
        $this->scoped(function () {
            $this->channel(); $this->rule(); $finding=$this->finding();
            $finding->advisory->update(['raw'=>['copyrights'=>['defiant'=>['notice'=>'<!channel> copyright','license'=>'[click](javascript:bad) <script>unsafe</script>']]]]);
            $this->plan($this->event($finding));
            $builder=app(AlertMessage::class); $message=$builder->build(NotificationLog::all()->all());
            $slack=$builder->slack($message); $teams=$builder->teams($message);
            $this->assertFalse($slack['mrkdwn']);
            $this->assertStringNotContainsString('<!channel>',$slack['text']);
            $this->assertStringContainsString('&lt;!channel&gt;',$slack['text']);
            $this->assertSame('plain_text',$slack['blocks'][3]['text']['type']);
            $this->assertFalse($slack['blocks'][3]['text']['emoji']);
            $credit=$teams['attachments'][0]['content']['body'][3]['text'];
            $this->assertStringNotContainsString('[click]',$credit);
            $this->assertStringNotContainsString('<script>',$credit);
        });
    }

    public function test_long_slack_notices_are_split_without_losing_a_single_character(): void
    {
        $this->scoped(function () {
            $this->channel(); $this->rule(); $finding=$this->finding();
            $license=str_repeat('é complete license clause. ',300).'FINAL CLAUSE';
            $finding->advisory->update(['raw'=>['copyrights'=>['defiant'=>['notice'=>'Copyright fixture','license'=>$license]]]]);
            $this->plan($this->event($finding));
            $builder=app(AlertMessage::class); $message=$builder->build(NotificationLog::all()->all());
            $slack=$builder->slack($message); $parts=[];
            foreach (array_slice($slack['blocks'],3,-1) as $block) {
                $this->assertLessThanOrEqual(3000,mb_strlen($block['text']['text']));
                $parts[]=$block['text']['text'];
            }
            $this->assertSame(app(\App\Sources\SourceAttribution::class)->text($message['items'][0]['source']),implode('',$parts));
            $this->assertStringContainsString($license,implode('',$parts));
        });
    }

    public function test_oversized_teams_notice_fails_before_network_without_discarding_license_text(): void
    {
        $this->scoped(function () {
            $channel=$this->channel('teams'); $this->rule(); $finding=$this->finding();
            $finding->advisory->update(['raw'=>['copyrights'=>['defiant'=>['notice'=>'Copyright fixture','license'=>str_repeat('License clause. ',4000)]]]]);
            $this->plan($this->event($finding)); $log=NotificationLog::first(); $this->send($log,'teams');
            $this->assertSame('failed',$log->fresh()->result);
            $this->assertStringContainsString('complete source notices',$log->fresh()->error);
            $this->assertNull($log->fresh()->sent_at);
            Http::assertNothingSent();
        });
    }

    public function test_oversized_slack_notice_fails_before_network_without_truncating_the_notice(): void
    {
        $this->scoped(function () {
            $this->channel(); $this->rule(); $finding=$this->finding();
            $finding->advisory->update(['raw'=>['copyrights'=>['defiant'=>['notice'=>'Copyright fixture','license'=>str_repeat('Complete license clause. ',7000)]]]]);
            $this->plan($this->event($finding)); $log=NotificationLog::first(); $this->send($log);
            $this->assertSame('failed',$log->fresh()->result);
            $this->assertStringContainsString('complete source notices',$log->fresh()->error);
            Http::assertNothingSent();
        });
    }

    public function test_ten_finding_digest_keeps_notices_inside_normal_destination_limits(): void
    {
        $this->scoped(function () {
            $this->channel(); $this->rule();
            for ($i=0;$i<10;$i++) {
                $finding=$this->finding();
                $finding->advisory->update(['raw'=>['copyrights'=>['defiant'=>['notice'=>'Copyright Defiant fixture','license'=>str_repeat('Full supplied license clause. ',35)]]]]);
                $this->plan($this->event($finding));
            }
            $builder=app(AlertMessage::class); $message=$builder->build(NotificationLog::all()->all());
            $this->assertCount(10,$message['items']);
            $slack=$builder->slack($message); $teams=$builder->teams($message);
            $this->assertLessThanOrEqual(50,count($slack['blocks']));
            $this->assertLessThanOrEqual(24000,strlen(json_encode($teams)));
            $this->assertSame(10,substr_count(json_encode($slack['blocks']),'Copyright Defiant fixture'));
            $this->assertSame(10,substr_count($slack['text'],'Copyright Defiant fixture'));
            $this->assertSame(10,substr_count(json_encode($teams),'Copyright Defiant fixture'));
        });
    }

    public function test_new_findings_obey_threshold_and_repeated_events_do_not_send_twice(): void
    {
        $this->scoped(function () {
            $channel=$this->channel(); $this->rule();
            $low=$this->event($this->finding('Low')); $this->plan($low); $this->assertSame(0,NotificationLog::count());
            $finding=$this->finding(); $event=$this->event($finding); $this->plan($event); $this->plan($event);
            $this->plan($this->event($finding,'reopened'));
            $this->assertSame(1,NotificationLog::count());
            Notification::assertSentOnDemand(CandlerAlert::class,fn ($n)=>$n->type==='slack');
            Http::fake([$this->slack=>Http::response('ok')]);
            $log=NotificationLog::first(); $this->send($log); $this->send($log);
            $this->assertSame('sent',$log->fresh()->result); Http::assertSentCount(1);
        });
    }
    public function test_low_severity_kev_bypasses_critical_threshold_and_daily_mode_for_every_channel(): void
    {
        $this->scoped(function () {
            foreach (['email','slack','teams'] as $type) $this->channel($type);
            $this->rule(['min_severity'=>'Critical','mode'=>'daily_digest']);
            $this->plan($this->event($this->finding('Low',true)));
            $this->assertSame(3,NotificationLog::where('kind','kev')->where('result','pending')->count());
            $this->assertSame(0,NotificationLog::where('result','waiting')->count());
            Notification::assertCount(3);
        });
    }
    public function test_newly_kev_escalation_sends_after_an_ordinary_alert_but_only_once(): void
    {
        $this->scoped(function () {
            $this->channel(); $this->rule(); $finding=$this->finding();
            $this->plan($this->event($finding)); $ordinary=NotificationLog::first();
            Http::fake([$this->slack=>Http::response('ok')]); $this->send($ordinary);
            $finding->update(['kev'=>true]); $this->plan($this->event($finding,'became_kev')); $this->plan($this->event($finding,'became_kev'));
            $this->assertSame(2,NotificationLog::count());
            $kev=NotificationLog::where('kind','kev')->first(); $this->send($kev); Http::assertSentCount(2);
        });
    }
    public function test_kev_cancels_a_waiting_digest_instead_of_sending_it_again(): void
    {
        $this->scoped(function () {
            $this->channel(); $this->rule(['mode'=>'daily_digest']); $finding=$this->finding();
            $this->plan($this->event($finding)); $ordinary=NotificationLog::first(); $this->assertSame('waiting',$ordinary->result);
            $finding->update(['kev'=>true]); $this->plan($this->event($finding,'became_kev'));
            $this->assertSame('skipped',$ordinary->fresh()->result); $this->assertSame('pending',NotificationLog::where('kind','kev')->value('result'));
        });
    }
    public function test_digest_waits_for_team_local_hour_and_repeated_runs_do_not_repeat(): void
    {
        $this->scoped(function () {
            $this->channel(); $this->rule(['mode'=>'daily_digest','timezone'=>'America/Chicago','digest_hour'=>9]);
            $this->plan($this->event($this->finding()));
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-29 13:00:00','UTC'));
            app()->call([new SendDigests,'handle']); $this->assertSame('waiting',NotificationLog::first()->result);
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-29 14:00:00','UTC'));
            app()->call([new SendDigests,'handle']); app()->call([new SendDigests,'handle']);
            $this->assertSame(1,DigestRun::count()); $this->assertSame('pending',NotificationLog::first()->result); Notification::assertCount(1);
        });
    }
    public function test_dst_repeated_hour_sends_once_and_skipped_hour_is_caught_up(): void
    {
        $this->scoped(function () {
            $this->channel(); $rule=$this->rule(['mode'=>'daily_digest','timezone'=>'America/New_York','digest_hour'=>1]);
            $this->plan($this->event($this->finding()));
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-01 05:00:00','UTC')); app()->call([new SendDigests,'handle']);
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-01 06:00:00','UTC')); app()->call([new SendDigests,'handle']);
            $this->assertSame(1,DigestRun::count()); Notification::assertCount(1);
            $rule->update(['digest_hour'=>2]); $this->plan($this->event($this->finding()));
            $this->travelTo(\Carbon\CarbonImmutable::parse('2027-03-14 07:00:00','UTC')); app()->call([new SendDigests,'handle']);
            $this->assertSame(2,DigestRun::count()); Notification::assertCount(2);
        });
    }
    public function test_settings_and_webhook_secrets_are_encrypted_hidden_and_not_flashed(): void
    {
        $base='/'.$this->owner->currentTeam->slug.'/settings/alerts';
        $this->post($base.'/channels',['type'=>'slack','name'=>'Team channel','webhook_url'=>$this->slack])->assertRedirect();
        $this->assertStringNotContainsString('hooks.slack.com',DB::table('alert_channels')->value('config'));
        $this->get($base)->assertOk()->assertDontSee($this->slack);
        $this->scoped(fn ()=>$this->assertArrayNotHasKey('config',AlertChannel::first()->toArray()));
        $this->post($base.'/channels',['type'=>'slack','name'=>'Bad channel','webhook_url'=>'https://evil.test/secret'])->assertSessionHasErrors('webhook_url')->assertSessionMissing('_old_input.webhook_url');
    }
    public function test_email_test_uses_verified_admins_and_owners_by_default(): void
    {
        $admin=User::factory()->withTwoFactor()->create(); $member=User::factory()->withTwoFactor()->create();
        $this->owner->currentTeam->members()->attach($admin,['role'=>'admin']); $this->owner->currentTeam->members()->attach($member,['role'=>'member']);
        $this->scoped(function () use ($admin,$member) {
            $channel=$this->channel('email'); $log=app(AlertPlanner::class)->test($channel); $this->send($log,'email');
            $this->assertSame('sent',$log->fresh()->result); $this->assertNotNull($channel->fresh()->verified_at);
            Mail::assertSent(CandlerAlertMail::class,fn ($mail)=>$mail->hasTo($this->owner->email) && $mail->hasTo($admin->email) && !$mail->hasTo($member->email) && $mail->messageData['test']);
        });
    }
    public function test_email_custom_recipients_are_rechecked_against_current_team_membership(): void
    {
        $other=User::factory()->withTwoFactor()->create();
        $this->scoped(function () use ($other) {
            $channel=$this->channel('email'); $channel->update(['config'=>['recipient_ids'=>[$other->id]]]);
            $log=app(AlertPlanner::class)->test($channel); $this->send($log,'email');
            $this->assertSame('failed',$log->fresh()->result); Mail::assertNothingSent();
        });
    }
    public function test_teams_adaptive_card_uses_the_documented_envelope(): void
    {
        $this->scoped(function () {
            $channel=$this->channel('teams'); $this->plan($this->event($this->finding('Low',true)));
            Http::fake([$this->teams=>Http::response('',202)]); $log=NotificationLog::first(); $this->send($log,'teams');
            $this->assertSame('sent',$log->fresh()->result);
        });
        Http::assertSent(fn ($r)=>$r['type']==='message' && $r['attachments'][0]['contentType']==='application/vnd.microsoft.card.adaptive' && $r['attachments'][0]['content']['type']==='AdaptiveCard' && str_contains(json_encode($r->data()),'KEV: known exploited'));
    }
    public function test_slack_has_text_severity_cve_version_and_finding_link(): void
    {
        $this->scoped(function () {
            $this->channel(); $this->plan($this->event($this->finding()));
            Http::fake([$this->slack=>Http::response('ok')]); $this->send(NotificationLog::first());
        });
        Http::assertSent(function ($r) { $body=json_encode($r->data()); return str_contains($body,'High') && str_contains($body,'CVE-2020-10000') && str_contains($body,'test-plugin 1.0') && str_contains($body,'#finding-'); });
    }
    public function test_provider_failure_is_visible_and_secrets_are_not_stored_in_errors(): void
    {
        $this->scoped(function () {
            $channel=$this->channel(); $log=app(AlertPlanner::class)->test($channel);
            Http::fake([$this->slack=>Http::response('secret-provider-body '.$this->slack,403)]); $this->send($log);
            $this->assertSame('failed',$log->fresh()->result); $this->assertNull($channel->fresh()->verified_at);
            $this->assertStringContainsString('403',$channel->fresh()->last_error); $this->assertStringNotContainsString('secret',$log->fresh()->error);
            $this->send($log); Http::assertSentCount(1);
        });
    }
    public function test_unknown_transport_outcome_is_not_retried(): void
    {
        $this->scoped(function () {
            $channel=$this->channel(); $log=app(AlertPlanner::class)->test($channel);
            Http::fake([$this->slack=>Http::failedConnection()]); $this->send($log); $this->send($log);
            $this->assertSame('unknown',$log->fresh()->result); $this->assertNotNull($channel->fresh()->last_error);
            Http::assertSentCount(1);
        });
    }
    public function test_changed_or_removed_channel_does_not_send_queued_work(): void
    {
        $this->scoped(function () {
            $channel=$this->channel(); $log=app(AlertPlanner::class)->test($channel);
            $channel->update(['revision'=>2]); $this->send($log); $this->assertSame('skipped',$log->fresh()->result);
            $other=app(AlertPlanner::class)->test($channel); $channel->delete(); $this->send($other); $this->assertSame('skipped',$other->fresh()->result);
        }); Http::assertNothingSent();
    }
    public function test_pending_check_is_deferred_and_resolved_finding_is_not_sent(): void
    {
        $this->scoped(function () {
            $this->channel(); $finding=$this->finding(); $event=$this->event($finding);
            $finding->update(['affects_current_version'=>null]); $this->plan($event); $this->assertNull($event->fresh()->alerts_dispatched_at);
            $finding->update(['affects_current_version'=>true]); $this->plan($event); $log=NotificationLog::first();
            $finding->update(['affects_current_version'=>null]); $this->send($log); $this->assertSame('pending',$log->fresh()->result);
            $finding->update(['affects_current_version'=>false,'status'=>'resolved']); $this->send($log); $this->assertSame('skipped',$log->fresh()->result);
        }); Http::assertNothingSent();
    }
    public function test_all_new_alert_models_fail_closed_without_a_team_and_deny_other_team_policies(): void
    {
        $records=$this->scoped(function () {
            $channel=$this->channel(); $rule=$this->rule(); $log=app(AlertPlanner::class)->test($channel);
            $run=DigestRun::create(['alert_channel_id'=>$channel->id,'local_date'=>'2026-10-29','created_at'=>now()]);
            return [$channel,$rule,$log,$run];
        });
        $other=User::factory()->withTwoFactor()->create();
        foreach ($records as $record) {
            $this->assertSame(0,$record::count());
            $this->scoped(function () use ($record,$other) { $this->assertNull($record::find($record->id)); $this->assertFalse(Gate::forUser($other)->allows('view',$record)); },$other);
            $this->scoped(fn ()=>$this->assertTrue(Gate::forUser($this->owner)->allows('view',$record)));
        }
    }
    public function test_members_and_viewers_cannot_manage_or_test_channels_and_other_team_ids_are_denied(): void
    {
        $channel=$this->scoped(fn ()=>$this->channel()); $base='/'.$this->owner->currentTeam->slug.'/settings/alerts';
        foreach (['member','viewer'] as $role) {
            $user=User::factory()->withTwoFactor()->create(); $this->owner->currentTeam->members()->attach($user,['role'=>$role]); $this->actingAs($user);
            $this->get($base)->assertForbidden(); $this->post($base.'/channels')->assertForbidden();
            $this->post($base.'/channels/'.$channel->id.'/test')->assertForbidden(); $this->patch($base.'/channels/'.$channel->id)->assertForbidden();
            $this->delete($base.'/channels/'.$channel->id)->assertForbidden(); $this->put($base.'/rules')->assertForbidden();
        }
        $this->actingAs($this->owner); $other=User::factory()->withTwoFactor()->create(); $foreign=$this->scoped(fn ()=>$this->channel(),$other);
        $this->post($base.'/channels/'.$foreign->id.'/test')->assertNotFound();
        app(AlertDelivery::class)->send($other->current_team_id,[$channel->id],'slack'); Http::assertNothingSent();
    }
    public function test_test_endpoint_is_rate_limited_and_channel_changes_are_audited(): void
    {
        $base='/'.$this->owner->currentTeam->slug.'/settings/alerts';
        $this->post($base.'/channels',['type'=>'email','name'=>'Email'])->assertRedirect(); $id=$this->scoped(fn ()=>AlertChannel::value('id'));
        for ($i=0;$i<6;$i++) $this->post($base.'/channels/'.$id.'/test')->assertRedirect();
        $this->post($base.'/channels/'.$id.'/test')->assertTooManyRequests();
        $this->put($base.'/rules',['min_severity'=>'Critical','mode'=>'daily_digest','digest_hour'=>9,'timezone'=>'America/Chicago'])->assertRedirect();
        $this->patch($base.'/channels/'.$id,['name'=>'Updated email'])->assertRedirect();
        $this->delete($base.'/channels/'.$id)->assertRedirect();
        foreach (['alert_channel.added','alert_channel.changed','alert_channel.removed','alert_rule.changed'] as $action) $this->assertDatabaseHas('audit_log',['team_id'=>$this->owner->current_team_id,'action'=>$action]);
    }

    public function test_real_laravel_queued_notification_is_encrypted_and_delivers_through_custom_channel(): void
    {
        Notification::swap(new \Illuminate\Notifications\ChannelManager(app()));
        app()->forgetInstance('queue'); Queue::clearResolvedInstance('queue');
        config(['queue.default'=>'database']);
        $log=$this->scoped(fn ()=>app(AlertPlanner::class)->test($this->channel('email')));
        $payload=json_decode(DB::table('jobs')->where('queue','alerts')->value('payload'),true);
        $this->assertIsArray($payload);
        $this->assertStringNotContainsString('CandlerAlert',$payload['data']['command']);
        $job=Queue::connection('database')->pop('alerts'); $this->assertNotNull($job); $job->fire();
        $this->scoped(fn ()=>$this->assertSame('sent',$log->fresh()->result));
        Mail::assertSent(CandlerAlertMail::class); $this->assertNull(app(TenantContext::class)->id());
    }
    public function test_a_log_mailer_does_not_pass_a_delivery_test(): void
    {
        Mail::swap(new \Illuminate\Mail\MailManager(app())); config(['mail.default'=>'log']);
        $this->scoped(function () {
            $channel=$this->channel('email'); $log=app(AlertPlanner::class)->test($channel); $this->send($log,'email');
            $this->assertSame('failed',$log->fresh()->result); $this->assertNull($channel->fresh()->verified_at);
            $this->assertStringContainsString('does not deliver',$log->fresh()->error);
        });
    }
    public function test_recovery_never_mixes_real_alerts_into_test_messages(): void
    {
        $this->scoped(function () {
            $channel=$this->channel(); app(AlertPlanner::class)->test($channel);
            $finding=$this->finding(); $this->plan($this->event($finding));
            Notification::fake(); app()->call([new RecoverAlerts,'handle']);
            Notification::assertCount(2);
            Notification::assertSentOnDemand(CandlerAlert::class,function ($notification) {
                $kinds=NotificationLog::whereIn('id',$notification->deliveryIds)->pluck('kind')->unique();
                return $kinds->count()===1 && $kinds->first()==='test';
            });
        });
    }
    public function test_interrupted_send_is_marked_unknown_without_resending(): void
    {
        $this->scoped(function () {
            $log=app(AlertPlanner::class)->test($this->channel());
            $log->update(['result'=>'sending','attempted_at'=>now()->subHours(2)]);
            Notification::fake(); app()->call([new RecoverAlerts,'handle']);
            $this->assertSame('unknown',$log->fresh()->result); Notification::assertNothingSent();
        });
    }
    public function test_digest_mail_groups_distinct_assets_with_the_same_name_separately_worst_first(): void
    {
        $this->scoped(function () {
            $this->channel('email'); $this->rule(['min_severity'=>'Low']);
            $high=$this->finding('High'); $critical=$this->finding('Critical');
            $this->plan($this->event($high)); $this->plan($this->event($critical));
            $data=app(AlertMessage::class)->build(NotificationLog::all()->all());
            $this->assertSame('Critical',$data['items'][0]['severity']);
            $html=(new CandlerAlertMail($data,'test'))->render();
            $this->assertSame(2,substr_count($html,'<h2>Test asset</h2>'));
        });
    }
    public function test_a_forged_delivery_team_cannot_send_another_teams_real_log(): void
    {
        $log=$this->scoped(fn ()=>app(AlertPlanner::class)->test($this->channel()));
        $other=User::factory()->withTwoFactor()->create();
        app(AlertDelivery::class)->send($other->current_team_id,[$log->id],'slack');
        $this->scoped(fn ()=>$this->assertSame('pending',$log->fresh()->result)); Http::assertNothingSent();
    }
    public function test_log_parent_foreign_key_rejects_a_channel_from_another_team(): void
    {
        $channel=$this->scoped(fn ()=>$this->channel()); $other=User::factory()->withTwoFactor()->create();
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->scoped(fn ()=>NotificationLog::create(['alert_channel_id'=>$channel->id,'channel_revision'=>1,'kind'=>'test','delivery_key'=>str_repeat('a',64)]),$other);
    }
    public function test_payload_uses_the_checked_version_when_component_changes_later(): void
    {
        $this->scoped(function () {
            $this->channel(); $finding=$this->finding(); $this->plan($this->event($finding)); $log=NotificationLog::first();
            $component=$finding->component; $component->setRelation('asset_snapshot',$component->asset);
            $finding->load('advisory'); $finding->setRelation('component_snapshot',$component); $log->setRelation('finding_snapshot',$finding);
            Component::whereKey($component->id)->update(['version'=>'9.0']);
            $data=app(AlertMessage::class)->build([$log]); $this->assertSame('1.0',$data['items'][0]['version']);
        });
    }
    public function test_ignored_findings_suppress_ordinary_alerts_but_kev_still_escalates(): void
    {
        $this->scoped(function () {
            $this->channel(); $finding=$this->finding();
            $finding->update(['status'=>'ignored','ignored_reason'=>'Accepted temporarily','ignored_by'=>$this->owner->id]);
            $this->plan($this->event($finding)); $this->assertSame(0,NotificationLog::count());
            $finding->update(['kev'=>true]); $this->plan($this->event($finding,'became_kev')); $this->assertSame('kev',NotificationLog::first()->kind);
        });
    }
    #[DataProvider('unsafeUrls')]
    public function test_webhooks_reject_arbitrary_hosts_ports_and_credentials(string $type,string $url): void
    {
        $this->expectException(ValidationException::class); WebhookDestination::validate($type,$url);
    }
    public static function unsafeUrls(): array
    {
        return [['slack','http://hooks.slack.com/services/T/B/secret'],['slack','https://evil.test/services/T/B/secret'],['slack','https://hooks.slack.com.evil.test/services/T/B/secret'],['slack','https://user@hooks.slack.com/services/T/B/secret'],['slack','https://hooks.slack.com:444/services/T/B/secret'],['teams','https://127.0.0.1/workflows/x/triggers/manual/paths/invoke?sig=x'],['teams','https://example.logic.azure.com.evil.test/workflows/x/triggers/manual/paths/invoke?sig=x'],['teams','https://outlook.office.com/webhook/classic']];
    }
}
