<?php

namespace App\Alerts;

use App\Models\AlertChannel;
use App\Models\AlertRule;
use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\NotificationLog;
use App\Notifications\CandlerAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

final class AlertPlanner
{
    public function plan(int $eventId, ?int $channelId = null, bool $finish = true, bool $durable = false): void
    {
        DB::transaction(function () use ($eventId, $channelId, $finish, $durable) {
            $event = FindingEvent::lockForUpdate()->findOrFail($eventId);
            if ($event->alerts_dispatched_at || ! in_array($event->event, ['detected', 'reopened', 'became_kev'], true)) {
                return;
            }
            $finding = Finding::findOrFail($event->finding_id);
            if ($finding->affects_current_version === null && $finding->status !== 'resolved') {
                return;
            }
            if ($finding->affects_current_version === true && $finding->status !== 'resolved') {
                $rule = AlertRule::first();
                $eligible = $finding->kev || ($finding->status !== 'ignored' && Severity::rank($finding->advisory->severity) >= Severity::rank($rule?->min_severity ?? 'High'));
                if ($eligible) {
                    foreach (AlertChannel::when($channelId !== null, fn ($query) => $query->whereKey($channelId))->get() as $channel) {
                        $kind = $finding->kev ? 'kev' : 'initial';
                        if ($kind === 'kev') {
                            NotificationLog::where('finding_id', $finding->id)->where('alert_channel_id', $channel->id)->where('kind', 'initial')->whereIn('result', ['waiting', 'pending'])->update(['result' => 'skipped', 'error' => 'Replaced by immediate KEV alert.']);
                        }
                        $log = NotificationLog::firstOrCreate(['delivery_key' => hash('sha256', $finding->team_id.'|'.$finding->id.'|'.$channel->id.'|'.$kind)], [
                            'finding_id' => $finding->id, 'alert_channel_id' => $channel->id, 'channel_revision' => $channel->revision, 'kind' => $kind,
                            'result' => $kind !== 'kev' && $rule?->mode === 'daily_digest' ? 'waiting' : 'pending',
                        ]);
                        if ($log->result === 'pending') {
                            $this->queue([$log->id], $channel, $durable);
                        }
                    }
                }
            }
            if ($finish) {
                $event->update(['alerts_dispatched_at' => now()]);
            }
        });
    }

    public function test(AlertChannel $channel): NotificationLog
    {
        return DB::transaction(function () use ($channel) {
            $log = NotificationLog::create(['alert_channel_id' => $channel->id, 'channel_revision' => $channel->revision, 'kind' => 'test', 'delivery_key' => hash('sha256', Str::uuid()->toString()), 'result' => 'pending']);
            $this->queue([$log->id], $channel);

            return $log;
        });
    }

    public function queue(array $ids, AlertChannel $channel, bool $durable = false): void
    {
        if ($durable || config('cloud-trial.durable_work')) {
            app(CloudAlertProgress::class)->queue($ids, $channel);

            return;
        }
        DB::afterCommit(fn () => Notification::route('candler', $ids)->notify(new CandlerAlert((int) $channel->team_id, $ids, $channel->type)));
    }
}
