<?php

namespace App\Alerts;

use App\Mail\CandlerAlertMail;
use App\Models\{AlertChannel,AlertRule,Asset,Component,Finding,NotificationLog,Team};
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\{DB,Http,Mail};
use Throwable;

/** Delivery is claimed durably before network work. Uncertain outcomes are never automatically retried. */
final class AlertDelivery
{
    public function send(int $teamId,array $ids,string $type): void
    {
        if (!Team::find($teamId)) return;
        app(TenantContext::class)->run($teamId,function () use ($ids,$type) {
            [$channel,$logs]=DB::transaction(function () use ($ids,$type) {
                $logs=NotificationLog::whereIn('id',$ids)->where('result','pending')->lockForUpdate()->get();
                if ($logs->isEmpty()) return [null,[]];
                $channel=AlertChannel::find($logs->first()->alert_channel_id); $ready=[];
                foreach ($logs as $log) {
                    if (!$channel || $channel->type!==$type || $log->alert_channel_id!==$channel->id || $log->channel_revision!==$channel->revision) {
                        $log->update(['result'=>'skipped','error'=>'Channel was removed or changed before sending.']); continue;
                    }
                    if ($log->kind!=='test') {
                        $finding=Finding::find($log->finding_id); $component=$finding?->component;
                        if (!$finding || !$component || $component->removed_at || !$component->asset || $finding->affects_current_version===false || $finding->status==='resolved') {
                            $log->update(['result'=>'skipped','error'=>'Finding is no longer currently affected.']); continue;
                        }
                        if ($finding->affects_current_version===null || $finding->detected_version!==$component->version) continue;
                        if ($log->kind==='kev' && !$finding->kev) {
                            $log->update(['result'=>'skipped','error'=>'Finding is no longer listed as KEV.']); continue;
                        }
                        // Capture the checked version before network work. Never label a later edit as already checked.
                        $finding->load('advisory');
                        $component->setRelation('asset_snapshot',$component->asset);
                        $finding->setRelation('component_snapshot',$component);
                        $log->setRelation('finding_snapshot',$finding);
                        if ($log->kind==='initial') {
                            $rule=AlertRule::first();
                            if ($finding->kev || $finding->status==='ignored' || Severity::rank($finding->advisory->severity)<Severity::rank($rule?->min_severity??'High')) {
                                $log->update(['result'=>'skipped','error'=>$finding->kev?'Replaced by KEV escalation.':'Finding no longer meets the alert rule.']); continue;
                            }
                            if (!$log->digest_run_id && $rule?->mode==='daily_digest') {
                                $log->update(['result'=>'waiting']); continue;
                            }
                        }
                    }
                    $log->update(['result'=>'sending','attempted_at'=>now()]); $ready[]=$log;
                }
                return [$channel,$ready];
            });
            if (!$channel || $logs===[]) return;
            try {
                $builder=app(AlertMessage::class); $message=$builder->build($logs);
                if ($type==='email') $this->email($channel,$message,$logs);
                else $this->webhook($channel,$type==='slack'?$builder->slack($message):$builder->teams($message));
                $this->finish($channel,$logs,'sent',null);
            } catch (DeliveryFailure $error) {
                $this->finish($channel,$logs,$error->mayHaveSent?'unknown':'failed',$error->getMessage());
            } catch (Throwable) {
                $this->finish($channel,$logs,'unknown','Delivery outcome is unknown. Check the destination before sending another test.');
            }
        });
    }

    private function email(AlertChannel $channel,array $message,array $logs): void
    {
        $transport=config('mail.mailers.'.config('mail.default').'.transport');
        if (!Mail::isFake() && (!$transport || in_array($transport,['log','array','failover','roundrobin'],true))) {
            throw new DeliveryFailure('Email is not configured with a real sending service. A log or test mailer does not deliver email.');
        }
        $team=Team::findOrFail($channel->team_id); $selected=$channel->config['recipient_ids']??[];
        $members=$team->members()->whereNotNull('email_verified_at');
        $selected ? $members->whereIn('users.id',$selected) : $members->wherePivotIn('role',['owner','admin']);
        $emails=$members->pluck('email')->all();
        if ($emails===[]) throw new DeliveryFailure('No verified team members are selected to receive email.');
        $keys=array_map(fn ($log)=>$log->delivery_key,$logs); sort($keys);
        $result=Mail::to($emails)->send(new CandlerAlertMail($message,hash('sha256',implode('|',$keys))));
        if ($result===null && !Mail::isFake()) throw new DeliveryFailure('Email was not accepted for sending. Check the mail service settings.');
    }

    private function webhook(AlertChannel $channel,array $payload): void
    {
        try { $url=WebhookDestination::validate($channel->type,$channel->config['webhook_url']??''); }
        catch (\Illuminate\Validation\ValidationException) { throw new DeliveryFailure('The saved webhook address is invalid. Update the channel.'); }
        try {
            $response=Http::asJson()->connectTimeout(10)->timeout(30)->withOptions(['allow_redirects'=>false])->post($url,$payload);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new DeliveryFailure('The alert service could not be reached or did not confirm delivery. Check the destination before trying again.',true);
        }
        if (!$response->successful()) throw new DeliveryFailure('The alert service returned HTTP '.$response->status().'. Check the channel settings.',$response->status()>=500);
        if ($channel->type==='slack' && trim($response->body())!=='ok') throw new DeliveryFailure('Slack did not accept the message. Check the incoming webhook.');
    }

    private function finish(AlertChannel $channel,array $logs,string $result,?string $error): void
    {
        DB::transaction(function () use ($channel,$logs,$result,$error) {
            foreach ($logs as $log) $log->update(['result'=>$result,'sent_at'=>$result==='sent'?now():null,'error'=>$error]);
            $current=AlertChannel::find($channel->id);
            if ($current && $current->revision===$channel->revision) {
                $changes=['last_error'=>$error];
                if ($result==='sent' && collect($logs)->contains('kind','test')) $changes['verified_at']=now();
                $current->update($changes);
            }
        });
    }

    public function failed(int $teamId,array $ids): void
    {
        app(TenantContext::class)->run($teamId,function () use ($ids) {
            foreach (NotificationLog::whereIn('id',$ids)->whereIn('result',['pending','sending'])->get() as $log) {
                $unknown=$log->attempted_at!==null;
                $message=$unknown?'Worker stopped during delivery. Check the destination; no automatic retry will be made.':'Alert job failed before delivery. Check the worker and channel settings.';
                $log->update(['result'=>$unknown?'unknown':'failed','error'=>$message]);
                AlertChannel::whereKey($log->alert_channel_id)->where('revision',$log->channel_revision)->update(['last_error'=>$message]);
            }
        });
    }
}
