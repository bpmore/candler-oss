<?php

namespace Tests\Feature\Alerts;

use App\Alerts\AlertPlanner;
use App\Alerts\CloudAlertProgress;
use App\Feeds\CloudFeedProgress;
use App\Feeds\CloudOsvProgress;
use App\Jobs\ContinueCloudWork;
use App\Jobs\DispatchAlerts;
use App\Jobs\RecoverAlerts;
use App\Jobs\SendDigests;
use App\Models\Advisory;
use App\Models\AlertChannel;
use App\Models\AlertRule;
use App\Models\Asset;
use App\Models\CloudWorkItem;
use App\Models\Component;
use App\Models\DigestRun;
use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\NotificationLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CloudAlertProgressTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.alert-isolated' => array_replace(config('database.connections.sqlite'), ['database' => ':memory:', 'url' => null]),
            'database.default' => 'alert-isolated', 'cloud-trial.durable_work' => true, 'queue.default' => 'database',
            'queue.connections.database.connection' => 'alert-isolated', 'queue.connections.database.retry_after' => 600]);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->freezeTime();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DB::purge('alert-isolated');
        parent::tearDown();
    }

    private function scope(User $user, callable $operation): mixed
    {
        return app(TenantContext::class)->run($user->currentTeam->id, $operation);
    }

    private function channel(string $type = 'slack'): AlertChannel
    {
        return AlertChannel::create(['name' => 'Disposable', 'type' => $type,
            'config' => $type === 'email' ? ['recipient_ids' => []] : ['webhook_url' => 'https://hooks.slack.com/services/TEST/CHANNEL/secret']]);
    }

    private function event(): FindingEvent
    {
        $asset = Asset::create(['name' => 'Disposable', 'type' => 'wordpress_site', 'url' => 'https://example.test']);
        $component = Component::create(['asset_id' => $asset->id, 'ecosystem' => 'wp-plugin', 'name' => 'test', 'version' => '1.0', 'check_status' => 'matched']);
        $advisory = Advisory::create(['source' => 'wordfence', 'source_id' => (string) Str::uuid(), 'title' => 'Disposable',
            'cve_ids' => [], 'severity' => 'High', 'raw' => [], 'last_ingested_at' => now()]);
        $finding = Finding::create(['component_id' => $component->id, 'advisory_id' => $advisory->id, 'status' => 'open', 'kev' => false,
            'affects_current_version' => true, 'detected_version' => '1.0', 'matched_ranges' => [], 'first_seen_at' => now(), 'last_seen_at' => now()]);

        return FindingEvent::create(['finding_id' => $finding->id, 'event' => 'detected', 'details' => [], 'created_at' => now()]);
    }

    private function log(AlertChannel $channel, string $result = 'waiting'): NotificationLog
    {
        return NotificationLog::create(['alert_channel_id' => $channel->id, 'channel_revision' => $channel->revision, 'kind' => 'test',
            'delivery_key' => hash('sha256', (string) Str::uuid()), 'result' => $result]);
    }

    private function turn(CloudWorkItem $work): void
    {
        (new ContinueCloudWork($work->id))->handle(new CloudFeedProgress, new CloudOsvProgress);
    }

    private function drain(): void
    {
        for ($i = 0; $i < 500; $i++) {
            $work = CloudWorkItem::where('state', 'pending')->where('kind', '!=', 'alert-delivery')->orderBy('id')->first();
            if (! $work) {
                return;
            }
            $this->turn($work);
        }
        $this->fail('Disposable fanout did not finish.');
    }

    public function test_daily_digest_resumes_all_teams_channels_and_batches_without_duplicate_queue_inserts(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        foreach ([$a, $b] as $user) {
            $this->scope($user, function (): void {
                AlertRule::create(['min_severity' => 'High', 'mode' => 'daily_digest', 'digest_hour' => 0, 'timezone' => 'UTC']);
                foreach (['slack', 'email'] as $type) {
                    $channel = $this->channel($type);
                    foreach (range(1, $type === 'email' ? 201 : 11) as $_) {
                        $this->log($channel);
                    }
                }
            });
        }
        $producer = new SendDigests;
        $producer->handle(app(TenantContext::class));
        (unserialize(serialize($producer)))->handle(app(TenantContext::class));
        $this->drain();
        $this->assertSame(1, CloudWorkItem::where('kind', 'digest-fanout')->count());
        $this->assertSame(8, CloudWorkItem::where('kind', 'alert-delivery')->count());
        foreach ([$a, $b] as $user) {
            $this->scope($user, function (): void {
                $this->assertSame(2, DigestRun::count());
                $this->assertSame(212, NotificationLog::where('result', 'pending')->whereNotNull('cloud_delivery_work_item_id')->count());
                $this->assertSame(0, NotificationLog::where('result', 'waiting')->count());
            });
        }
        $before = DB::table('jobs')->count();
        (new SendDigests)->handle(app(TenantContext::class));
        $this->drain();
        $this->assertSame(8, CloudWorkItem::where('kind', 'alert-delivery')->count());
        $this->assertGreaterThan($before, DB::table('jobs')->count());
        Http::assertNothingSent();
    }

    public function test_event_channel_cursor_and_outbox_survive_replay_and_flag_rollback(): void
    {
        $user = User::factory()->create();
        [$event,$channels] = $this->scope($user, function (): array {
            AlertRule::create(['min_severity' => 'High', 'mode' => 'immediate', 'digest_hour' => 0, 'timezone' => 'UTC']);

            return [$this->event(), [$this->channel(), $this->channel(), $this->channel()]];
        });
        $producer = new DispatchAlerts($event->team_id, $event->id);
        config(['cloud-trial.durable_work' => false]);
        $producer->handle(app(TenantContext::class), app(AlertPlanner::class));
        $work = CloudWorkItem::where('kind', 'alert-event')->firstOrFail();
        $this->turn($work);
        $this->assertSame($channels[0]->id, $work->fresh()->progress['cursor']);
        $this->drain();
        $this->scope($user, function () use ($event): void {
            $this->assertSame(3, NotificationLog::count());
            $this->assertSame(3, NotificationLog::whereNotNull('cloud_delivery_work_item_id')->count());
            $this->assertNotNull($event->fresh()->alerts_dispatched_at);
        });
        $before = DB::table('jobs')->count();
        (unserialize(serialize($producer)))->handle(app(TenantContext::class), app(AlertPlanner::class));
        $this->turn($work);
        $this->assertSame($before, DB::table('jobs')->count());
        Http::assertNothingSent();
    }

    public function test_cursor_failure_rolls_back_delivery_logs_work_and_real_queue_rows(): void
    {
        $user = User::factory()->create();
        $event = $this->scope($user, function (): FindingEvent {
            $this->channel();

            return $this->event();
        });
        $work = app(CloudAlertProgress::class)->startEvent($event->team_id, $event->id);
        $before = DB::table('jobs')->count();
        CloudWorkItem::updating(function (CloudWorkItem $work): void {
            if ($work->kind === 'alert-event' && ($work->progress['cursor'] ?? 0) > 0) {
                throw new \RuntimeException('Disposable checkpoint failure.');
            }
        });
        $this->turn($work);
        $this->assertSame('failed', $work->fresh()->state);
        $this->assertSame(0, $work->fresh()->progress['cursor']);
        $this->assertSame(0, CloudWorkItem::where('kind', 'alert-delivery')->count());
        $this->assertSame($before, DB::table('jobs')->count());
        $this->scope($user, fn () => $this->assertSame(0, NotificationLog::count()));
        Http::assertNothingSent();
    }

    public function test_pending_match_is_held_then_recovered_once_when_finding_becomes_known(): void
    {
        $user = User::factory()->create();
        $event = $this->scope($user, function (): FindingEvent {
            $this->channel();
            $event = $this->event();
            Finding::whereKey($event->finding_id)->update(['affects_current_version' => null]);

            return $event;
        });
        $work = app(CloudAlertProgress::class)->startEvent($event->team_id, $event->id);
        $this->turn($work);
        $this->assertSame('held', $work->fresh()->state);
        $before = DB::table('jobs')->count();
        app(CloudAlertProgress::class)->startEvent($event->team_id, $event->id);
        $this->assertSame($before, DB::table('jobs')->count());
        $this->scope($user, fn () => Finding::whereKey($event->finding_id)->update(['affects_current_version' => true]));
        app(CloudAlertProgress::class)->startEvent($event->team_id, $event->id);
        app(CloudAlertProgress::class)->startEvent($event->team_id, $event->id);
        $this->assertSame($before + 1, DB::table('jobs')->count());
        $this->drain();
        $this->assertSame(1, CloudWorkItem::where('kind', 'alert-delivery')->count());
        Http::assertNothingSent();
    }

    public function test_recovery_never_requeues_owned_delivery_and_marks_only_old_sending_unknown(): void
    {
        $user = User::factory()->create();
        [$owned,$stale,$fresh] = $this->scope($user, function (): array {
            $channel = $this->channel();
            $owned = $this->log($channel, 'pending');
            app(CloudAlertProgress::class)->queue([$owned->id], $channel);
            $stale = $this->log($channel, 'sending');
            $stale->update(['attempted_at' => now()->subHours(2)]);
            $fresh = $this->log($channel, 'sending');
            $fresh->update(['attempted_at' => now()]);

            return [$owned, $stale, $fresh];
        });
        $producer = new RecoverAlerts;
        $producer->handle(app(TenantContext::class));
        $this->drain();
        (new RecoverAlerts)->handle(app(TenantContext::class));
        $this->drain();
        $this->assertSame(1, CloudWorkItem::where('kind', 'alert-delivery')->count());
        $this->scope($user, function () use ($owned, $stale, $fresh): void {
            $this->assertSame('pending', $owned->fresh()->result);
            $this->assertSame('unknown', $stale->fresh()->result);
            $this->assertSame('sending', $fresh->fresh()->result);
        });
        Http::assertNothingSent();
    }

    public function test_disposable_delivery_runs_once_and_unknown_claim_is_never_retried(): void
    {
        $user = User::factory()->create();
        $log = $this->scope($user, function (): NotificationLog {
            $channel = $this->channel();
            $log = $this->log($channel, 'pending');
            app(CloudAlertProgress::class)->queue([$log->id], $channel);

            return $log;
        });
        $work = CloudWorkItem::where('kind', 'alert-delivery')->firstOrFail();
        Http::fake(['https://hooks.slack.com/services/TEST/CHANNEL/secret' => Http::response('ok')]);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->turn($work);
        $this->turn($work);
        $this->scope($user, fn () => $this->assertSame('sent', $log->fresh()->result));
        $this->assertSame('done', $work->fresh()->state);
        Http::assertSentCount(1);
    }

    public function test_expired_requested_delivery_becomes_unknown_without_any_new_provider_attempt(): void
    {
        $user = User::factory()->create();
        $log = $this->scope($user, function (): NotificationLog {
            $channel = $this->channel();
            $log = $this->log($channel, 'pending');
            app(CloudAlertProgress::class)->queue([$log->id], $channel);

            return $log;
        });
        $work = CloudWorkItem::where('kind', 'alert-delivery')->firstOrFail();
        $token = $work->claim();
        $work->requested($token);
        $this->scope($user, fn () => $log->update(['result' => 'sending', 'attempted_at' => now()]));
        $this->travel(400)->seconds();
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('unknown', $work->fresh()->state);
        $this->scope($user, fn () => $this->assertSame('unknown', $log->fresh()->result));
        Http::assertNothingSent();
    }

    public function test_failure_after_committed_intent_marks_even_unclaimed_pending_logs_unknown_immediately(): void
    {
        $user = User::factory()->create();
        $log = $this->scope($user, function (): NotificationLog {
            $channel = $this->channel();
            $log = $this->log($channel, 'pending');
            app(CloudAlertProgress::class)->queue([$log->id], $channel);

            return $log;
        });
        $work = CloudWorkItem::where('kind', 'alert-delivery')->firstOrFail();
        $failed = false;
        DB::listen(function (QueryExecuted $query) use (&$failed): void {
            if (! $failed && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'notifications_log')) {
                $failed = true;
                throw new \RuntimeException('Disposable interruption before delivery claim.');
            }
        });
        $this->turn($work);
        $this->turn($work);
        $this->assertSame('unknown', $work->fresh()->state);
        $this->scope($user, fn () => $this->assertSame('unknown', $log->fresh()->result));
        Http::assertNothingSent();
    }

    public function test_ambiguous_provider_status_is_preserved_without_replay_or_recovery_resend(): void
    {
        $user = User::factory()->create();
        $log = $this->scope($user, function (): NotificationLog {
            $channel = $this->channel();
            $log = $this->log($channel, 'pending');
            app(CloudAlertProgress::class)->queue([$log->id], $channel);

            return $log;
        });
        $work = CloudWorkItem::where('kind', 'alert-delivery')->firstOrFail();
        Http::fake(['https://hooks.slack.com/services/TEST/CHANNEL/secret' => Http::response('unavailable', 503)]);
        $this->turn($work);
        $this->turn($work);
        (new RecoverAlerts)->handle(app(TenantContext::class));
        $this->drain();
        $this->scope($user, fn () => $this->assertSame('unknown', $log->fresh()->result));
        $this->assertSame(1, CloudWorkItem::where('kind', 'alert-delivery')->count());
        Http::assertSentCount(1);
    }

    public function test_cross_team_event_and_log_ids_cannot_create_or_claim_delivery_work(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        [$channel,$log,$event] = $this->scope($a, function (): array {
            $channel = $this->channel();

            return [$channel, $this->log($channel, 'pending'), $this->event()];
        });
        $this->scope($b, fn () => app(CloudAlertProgress::class)->queue([$log->id], $channel));
        $this->assertNull(app(CloudAlertProgress::class)->startEvent($b->currentTeam->id, $event->id));
        $this->assertSame(0, CloudWorkItem::count());
        $this->scope($a, fn () => $this->assertNull($log->fresh()->cloud_delivery_work_item_id));
        Http::assertNothingSent();
    }

    public function test_delivery_refuses_outer_transaction_before_any_provider_intent_or_request(): void
    {
        $user = User::factory()->create();
        $log = $this->scope($user, function (): NotificationLog {
            $channel = $this->channel();
            $log = $this->log($channel, 'pending');
            app(CloudAlertProgress::class)->queue([$log->id], $channel);

            return $log;
        });
        $work = CloudWorkItem::where('kind', 'alert-delivery')->firstOrFail();
        DB::beginTransaction();
        try {
            $this->turn($work);
            $this->assertSame('failed', $work->fresh()->state);
            $this->scope($user, fn () => $this->assertSame('pending', $log->fresh()->result));
        } finally {
            DB::rollBack();
        }
        $this->assertSame('pending', $work->fresh()->state);
        Http::assertNothingSent();
    }
}
