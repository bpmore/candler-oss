<?php
namespace App\Findings;

use App\Models\{Asset,AuditLog,Finding,FindingEvent,User};
use Illuminate\Support\Facades\{Cache,DB,Gate};
use Illuminate\Validation\ValidationException;

final class FindingWorkflow
{
    public function apply(User $actor,array $selections,string $action,?string $reason=null): int
    {
        if (!in_array($action,['acknowledge','ignore','reopen'],true)) throw ValidationException::withMessages(['action'=>'Unknown finding action.']);
        if ($action==='ignore' && (!is_string($reason) || trim($reason)==='' || mb_strlen($reason)>2000)) throw ValidationException::withMessages(['reason'=>'Give a reason, up to 2,000 characters.']);
        if ($selections===[] || count($selections)>100) throw ValidationException::withMessages(['selections'=>'Choose between 1 and 100 findings.']);
        $plans=[]; $assets=[];
        foreach (array_unique($selections) as $selection) {
            if (!is_string($selection) || !preg_match('/^([1-9][0-9]*)\|(.{1,255})$/Du',$selection,$parts)) throw ValidationException::withMessages(['selections'=>'Invalid finding selection.']);
            $group=app(FindingCatalog::class)->group((int)$parts[1],$parts[2]);
            foreach ($group['records'] as $record) Gate::forUser($actor)->authorize('update',$record);
            $asset=$group['finding']->component->asset;
            if (!$asset || $asset->trashed()) throw ValidationException::withMessages(['action'=>'Removed assets have read-only finding history.']);
            $plans[]=[(int)$parts[1],$parts[2]]; $assets[]=$asset->id;
        }
        $assets=array_unique($assets); sort($assets); $locks=[];
        try {
            foreach ($assets as $id) { $lock=Cache::lock('candler:asset:'.$id,300); $lock->block(5); $locks[]=$lock; }
            return DB::transaction(function () use ($plans,$action,$reason,$actor) {
                $changed=0; $seen=[];
                foreach ($plans as [$id,$identifier]) {
                    $group=app(FindingCatalog::class)->group($id,$identifier);
                    foreach ($group['records'] as $record) {
                        if (isset($seen[$record->id])) continue; $seen[$record->id]=true;
                        $record=Finding::lockForUpdate()->findOrFail($record->id);
                        Gate::forUser($actor)->authorize('update',$record);
                        $asset=$record->component->asset;
                        if (!$asset || $asset->trashed()) throw ValidationException::withMessages(['action'=>'Removed assets have read-only history.']);
                        if ($record->affects_current_version===false) continue;
                        $from=$record->status;
                        $to=match ($action) { 'acknowledge'=>'acknowledged','ignore'=>'ignored','reopen'=>'open' };
                        if ($action==='acknowledge' && $from!=='open') continue;
                        if ($action==='reopen' && $from==='open') continue;
                        if ($action==='ignore' && $from==='ignored' && $record->ignored_reason===trim($reason)) continue;
                        $data=['status'=>$to,'resolved_at'=>null];
                        if ($action==='ignore') $data+=['ignored_reason'=>trim($reason),'ignored_by'=>$actor->id];
                        if ($action==='reopen') $data+=['ignored_reason'=>null,'ignored_by'=>null];
                        $record->update($data);
                        FindingEvent::create(['finding_id'=>$record->id,'user_id'=>$actor->id,'event'=>$action==='reopen'?'user_reopened':'user_'.$to,'details'=>['from'=>$from,'to'=>$to,'reason'=>$action==='ignore'?trim($reason):null],'created_at'=>now(),'alerts_dispatched_at'=>now()]);
                        AuditLog::create(['team_id'=>$record->team_id,'user_id'=>$actor->id,'action'=>$action==='reopen'?'finding.reopened':'finding.'.$to,'subject_type'=>Finding::class,'subject_id'=>$record->id,'details'=>['from'=>$from,'to'=>$to,'reason'=>$action==='ignore'?trim($reason):null]]);
                        $changed++;
                    }
                }
                return $changed;
            });
        } finally { foreach (array_reverse($locks) as $lock) $lock->release(); }
    }
}
