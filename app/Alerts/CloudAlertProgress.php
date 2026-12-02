<?php

namespace App\Alerts;

use App\Jobs\ContinueCloudWork;
use App\Models\AlertChannel;
use App\Models\AlertRule;
use App\Models\CloudWorkItem;
use App\Models\DigestRun;
use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\NotificationLog;
use App\Models\Team;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Bounded database fanout plus an atomic per-log delivery outbox. */
class CloudAlertProgress
{
    public function start(string $kind, ?string $operation): CloudWorkItem
    {
        if (! in_array($kind, ['digest-fanout', 'recover-fanout'], true)) {
            throw new RuntimeException('Unknown alert fanout.');
        }
        CloudWorkItem::requireDatabaseQueue();

        return DB::transaction(function () use ($kind, $operation): CloudWorkItem {
            $work = CloudWorkItem::firstOrCreate(['identity' => hash('sha256', $kind.':'.($operation ?? Str::uuid()))],
                ['kind' => $kind, 'payload' => ['stop_at' => (int) Team::max('id')], 'progress' => ['cursor' => 0]]);
            if ($work->wasRecentlyCreated) {
                ContinueCloudWork::dispatch($work->id)->beforeCommit();
            }

            return $work;
        });
    }

    public function startEvent(int $teamId, int $eventId): ?CloudWorkItem
    {
        if (! Team::find($teamId)) {
            return null;
        }
        CloudWorkItem::requireDatabaseQueue();

        return app(TenantContext::class)->run($teamId, function () use ($teamId, $eventId): ?CloudWorkItem {
            return DB::transaction(function () use ($teamId, $eventId): ?CloudWorkItem {
                $event = FindingEvent::lockForUpdate()->find($eventId);
                if (! $event || $event->alerts_dispatched_at || ! in_array($event->event, ['detected', 'reopened', 'became_kev'], true)) {
                    return null;
                }
                $work = CloudWorkItem::firstOrCreate(['identity' => hash('sha256', 'alert-event:'.$teamId.':'.$eventId)],
                    ['kind' => 'alert-event', 'payload' => ['team_id' => $teamId, 'event_id' => $eventId, 'stop_at' => (int) AlertChannel::max('id')],
                        'progress' => ['cursor' => 0]]);
                if ($work->wasRecentlyCreated) {
                    ContinueCloudWork::dispatch($work->id)->beforeCommit();
                } elseif ($work->state === 'held' && $work->phase === 'eligibility') {
                    $finding = Finding::find($event->finding_id);
                    if ($finding && ($finding->affects_current_version !== null || $finding->status === 'resolved')) {
                        $work->update(['state' => 'pending', 'phase' => 'start', 'attempts' => 0,
                            'payload' => array_replace($work->payload, ['stop_at' => (int) AlertChannel::max('id')])]);
                        ContinueCloudWork::dispatch($work->id)->beforeCommit();
                    }
                }

                return $work;
            });
        });
    }

    public function queue(array $ids, AlertChannel $channel): void
    {
        CloudWorkItem::requireDatabaseQueue();
        foreach (array_chunk(array_values(array_unique($ids)), $channel->type === 'email' ? 200 : 10) as $batch) {
            DB::transaction(function () use ($batch, $channel): void {
                $ready = NotificationLog::whereIn('id', $batch)->where('alert_channel_id', $channel->id)->where('result', 'pending')
                    ->whereNull('cloud_delivery_work_item_id')->orderBy('id')->lockForUpdate()->pluck('id')->all();
                if ($ready === []) {
                    return;
                }
                $work = CloudWorkItem::create(['identity' => hash('sha256', 'alert-delivery:'.$channel->team_id.':'.$channel->id.':'.$channel->revision.':'.implode(',', $ready)),
                    'kind' => 'alert-delivery', 'payload' => ['team_id' => (int) $channel->team_id, 'channel_id' => (int) $channel->id, 'ids' => $ready, 'type' => $channel->type],
                    'progress' => []]);
                NotificationLog::whereIn('id', $ready)->update(['cloud_delivery_work_item_id' => $work->id]);
                ContinueCloudWork::dispatch($work->id)->beforeCommit();
            });
        }
    }

    public function step(CloudWorkItem $work, string $token): void
    {
        if (in_array($work->kind, ['digest-fanout', 'recover-fanout'], true)) {
            $this->fanout($work, $token);

            return;
        }
        $team = $work->payload['team_id'];
        if (! Team::find($team)) {
            $work->finish($token);

            return;
        }
        app(TenantContext::class)->run($team, function () use ($work, $token): void {
            match ($work->kind) {
                'digest-team' => $this->digestTeam($work, $token),
                'digest-channel' => $this->digestChannel($work, $token),
                'recover-team' => $this->recoverTeam($work, $token),
                'alert-event' => $this->event($work, $token),
                'alert-delivery' => $this->deliver($work, $token),
                default => throw new RuntimeException('Unknown alert checkpoint.'),
            };
        });
    }

    private function fanout(CloudWorkItem $work, string $token): void
    {
        $team = Team::where('id', '>', $work->progress['cursor'])->where('id', '<=', $work->payload['stop_at'])->orderBy('id')->first(['id']);
        if (! $team) {
            $work->finish($token);

            return;
        }
        $progress = $work->progress;
        $progress['cursor'] = $team->id;
        $work->advance($token, 'start', $progress, function () use ($work, $team): void {
            app(TenantContext::class)->run($team->id, function () use ($work, $team): void {
                $kind = $work->kind === 'digest-fanout' ? 'digest-team' : 'recover-team';
                $payload = ['team_id' => (int) $team->id, 'stop_channels' => (int) AlertChannel::max('id'),
                    'stop_events' => (int) FindingEvent::max('id'), 'stop_logs' => (int) NotificationLog::max('id'),
                    'cutoff' => now()->subHour()->format('Y-m-d H:i:s')];
                $this->child($kind, 'parent:'.$work->id.':team:'.$team->id, $payload, ['cursor' => 0], $kind === 'recover-team' ? 'events' : 'start');
            });
        });
    }

    private function digestTeam(CloudWorkItem $work, string $token): void
    {
        $channel = AlertChannel::where('id', '>', $work->progress['cursor'])->where('id', '<=', $work->payload['stop_channels'])->orderBy('id')->first();
        if (! $channel) {
            $work->finish($token);

            return;
        }
        $progress = $work->progress;
        $progress['cursor'] = $channel->id;
        $work->advance($token, 'start', $progress, function () use ($work, $channel): void {
            $rule = AlertRule::first();
            if (! $rule) {
                return;
            }
            $local = now()->timezone($rule->timezone);
            if ($rule->mode === 'daily_digest' && $local->hour < $rule->digest_hour) {
                return;
            }
            $run = null;
            if ($rule->mode === 'daily_digest') {
                $run = DigestRun::firstOrCreate(['alert_channel_id' => $channel->id, 'local_date' => $local->toDateString()], ['created_at' => now()]);
                if (! $run->wasRecentlyCreated) {
                    return;
                }
            }
            $this->child('digest-channel', 'parent:'.$work->id.':channel:'.$channel->id,
                ['team_id' => (int) $channel->team_id, 'channel_id' => (int) $channel->id, 'digest_run_id' => $run?->id,
                    'stop_at' => (int) NotificationLog::where('alert_channel_id', $channel->id)->where('result', 'waiting')->max('id')], ['cursor' => 0]);
        });
    }

    private function digestChannel(CloudWorkItem $work, string $token): void
    {
        $channel = AlertChannel::find($work->payload['channel_id']);
        if (! $channel) {
            $work->finish($token);

            return;
        }
        $logs = NotificationLog::where('alert_channel_id', $channel->id)->where('result', 'waiting')
            ->where('id', '>', $work->progress['cursor'])->where('id', '<=', $work->payload['stop_at'])->orderBy('id')
            ->limit($channel->type === 'email' ? 200 : 10)->get(['id']);
        if ($logs->isEmpty()) {
            $work->finish($token);

            return;
        }
        $progress = $work->progress;
        $progress['cursor'] = $logs->last()->id;
        $work->advance($token, 'start', $progress, function () use ($work, $logs, $channel): void {
            $ids = NotificationLog::whereIn('id', $logs->pluck('id'))->where('result', 'waiting')->lockForUpdate()->pluck('id')->all();
            NotificationLog::whereIn('id', $ids)->update(['result' => 'pending', 'digest_run_id' => $work->payload['digest_run_id']]);
            $this->queue($ids, $channel);
        });
    }

    private function recoverTeam(CloudWorkItem $work, string $token): void
    {
        $cursor = $work->progress['cursor'];
        if ($work->phase === 'events') {
            $rows = FindingEvent::whereIn('event', ['detected', 'reopened', 'became_kev'])->whereNull('alerts_dispatched_at')
                ->where('id', '>', $cursor)->where('id', '<=', $work->payload['stop_events'])->orderBy('id')->limit(100)->get(['id']);
        } elseif ($work->phase === 'stale') {
            $rows = NotificationLog::where('result', 'sending')->where('attempted_at', '<', $work->payload['cutoff'])
                ->where('id', '>', $cursor)->where('id', '<=', $work->payload['stop_logs'])->orderBy('id')->limit(100)->get(['id']);
        } elseif ($work->phase === 'pending') {
            $rows = NotificationLog::where('result', 'pending')->whereNull('cloud_delivery_work_item_id')->where('id', '>', $cursor)
                ->where('id', '<=', $work->payload['stop_logs'])->orderBy('id')->limit(200)->get();
        } else {
            throw new RuntimeException('Unknown recovery checkpoint.');
        }
        if ($rows->isEmpty()) {
            if ($work->phase === 'pending') {
                $work->finish($token);
            } else {
                $work->advance($token, $work->phase === 'events' ? 'stale' : 'pending', ['cursor' => 0]);
            }

            return;
        }
        $progress = $work->progress;
        $progress['cursor'] = $rows->last()->id;
        $work->advance($token, $work->phase, $progress, function () use ($work, $rows): void {
            if ($work->phase === 'events') {
                foreach ($rows as $row) {
                    $this->startEvent($work->payload['team_id'], $row->id);
                }
            } elseif ($work->phase === 'stale') {
                app(AlertDelivery::class)->failed($work->payload['team_id'], $rows->pluck('id')->all());
            } else {
                foreach ($rows->groupBy(fn ($log) => $log->alert_channel_id.'|'.($log->digest_run_id ?? 'immediate').'|'.$log->kind) as $group) {
                    $channel = AlertChannel::find($group->first()->alert_channel_id);
                    if (! $channel) {
                        NotificationLog::whereIn('id', $group->pluck('id'))->where('result', 'pending')->update(['result' => 'skipped', 'error' => 'Channel was removed.']);
                    } else {
                        $this->queue($group->pluck('id')->all(), $channel);
                    }
                }
            }
        });
    }

    private function event(CloudWorkItem $work, string $token): void
    {
        $event = FindingEvent::find($work->payload['event_id']);
        if (! $event || $event->alerts_dispatched_at) {
            $work->finish($token);

            return;
        }
        $finding = Finding::find($event->finding_id);
        if ($finding && $finding->affects_current_version === null && $finding->status !== 'resolved') {
            $work->finish($token, 'held', fn (CloudWorkItem $current) => $current->update(['phase' => 'eligibility']));

            return;
        }
        $channel = AlertChannel::where('id', '>', $work->progress['cursor'])->where('id', '<=', $work->payload['stop_at'])->orderBy('id')->first(['id']);
        if (! $channel) {
            $work->finish($token, 'done', fn () => FindingEvent::whereKey($event->id)->whereNull('alerts_dispatched_at')->update(['alerts_dispatched_at' => now()]));

            return;
        }
        $progress = $work->progress;
        $progress['cursor'] = $channel->id;
        $work->advance($token, 'start', $progress, fn () => app(AlertPlanner::class)->plan($event->id, $channel->id, false, true));
    }

    private function deliver(CloudWorkItem $work, string $token): void
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new RuntimeException('Delivery intent must commit outside a caller transaction.');
        }
        $work->requested($token);
        app(AlertDelivery::class)->send($work->payload['team_id'], $work->payload['ids'], $work->payload['type']);
        $work->finish($token);
    }

    public function markUncertain(CloudWorkItem $work): void
    {
        app(TenantContext::class)->run($work->payload['team_id'], function () use ($work): void {
            NotificationLog::whereIn('id', $work->payload['ids'])->where('cloud_delivery_work_item_id', $work->id)
                ->whereIn('result', ['pending', 'sending'])->update(['result' => 'unknown', 'error' => 'Worker stopped during delivery. Check the destination; no automatic retry will be made.']);
        });
    }

    private function child(string $kind, string $identity, array $payload, array $progress, string $phase = 'start'): CloudWorkItem
    {
        $work = CloudWorkItem::firstOrCreate(['identity' => hash('sha256', $kind.':'.$identity)],
            ['kind' => $kind, 'phase' => $phase, 'payload' => $payload, 'progress' => $progress]);
        if ($work->wasRecentlyCreated) {
            ContinueCloudWork::dispatch($work->id)->beforeCommit();
        }

        return $work;
    }
}
