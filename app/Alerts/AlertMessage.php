<?php
namespace App\Alerts;
use App\Models\{Asset,Component,Finding,NotificationLog,Team};
use Illuminate\Support\Str;
use App\Sources\SourceAttribution;

final class AlertMessage
{
    public function build(array $logs): array
    {
        $items=[]; $test=false; $digest=false;
        foreach ($logs as $log) {
            if ($log->kind==='test') { $test=true; continue; }
            $digest=$digest || $log->digest_run_id!==null;
            $finding=$log->relationLoaded('finding_snapshot') ? $log->getRelation('finding_snapshot') : Finding::with('advisory')->findOrFail($log->finding_id);
            $component=$finding->relationLoaded('component_snapshot') ? $finding->getRelation('component_snapshot') : Component::findOrFail($finding->component_id);
            $asset=$component->relationLoaded('asset_snapshot') ? $component->getRelation('asset_snapshot') : Asset::findOrFail($component->asset_id);
            $team=Team::findOrFail($log->team_id);
            $items[]=['asset_id'=>$asset->id,'asset'=>$asset->name,'component'=>$component->name,'version'=>$finding->detected_version,
                'severity'=>$finding->advisory->severity,'cves'=>$finding->advisory->cve_ids,
                'source'=>app(SourceAttribution::class)->forAdvisory($finding->advisory),
                'advisory'=>$finding->advisory->source_id,'title'=>Str::limit($finding->advisory->title,220),
                'kev'=>$finding->kev,'url'=>route('findings.show',['current_team'=>$team->slug,'findingId'=>$finding->id]).'#finding-'.$finding->id];
        }
        $worst=[];
        foreach ($items as $item) $worst[$item['asset_id']]=max($worst[$item['asset_id']]??0,Severity::rank($item['severity']));
        usort($items,fn ($a,$b)=>($worst[$b['asset_id']]<=>$worst[$a['asset_id']]) ?: strcmp($a['asset'],$b['asset']) ?: ($a['asset_id']<=>$b['asset_id']) ?: (Severity::rank($b['severity'])<=>Severity::rank($a['severity'])));
        $kev=collect($items)->contains('kev',true);
        return ['title'=>$test?'Candler test alert':($kev?'Candler: known exploited vulnerability':($digest?'Candler daily digest':'Candler vulnerability alert')),
            'test'=>$test,'digest'=>$digest,'items'=>$items,'notice'=>$test?'This is a test. No real vulnerability is being reported.':'Review known matches in Candler. Findings do not describe all possible security risks.'];
    }
    public function slack(array $message): array
    {
        $blocks=[['type'=>'header','text'=>['type'=>'plain_text','text'=>$message['title']]],['type'=>'section','text'=>['type'=>'plain_text','text'=>$message['notice']]]];
        foreach ($message['items'] as $item) {
            $text=$item['severity'].' · '.($item['kev']?'KEV: known exploited · ':'').implode(', ',$item['cves']?:[$item['advisory']])."\n".$item['component'].' '.$item['version']."\nAsset: ".$item['asset'];
            $blocks[]=['type'=>'section','text'=>['type'=>'plain_text','text'=>Str::limit($text,2500)]];
            foreach (mb_str_split(app(SourceAttribution::class)->text($item['source']), 2900) as $credit) {
                $blocks[]=['type'=>'section','text'=>['type'=>'plain_text','text'=>$credit,'emoji'=>false]];
            }
            $elements=[['type'=>'button','text'=>['type'=>'plain_text','text'=>'View finding'],'url'=>$item['url']]];
            if ($item['source']['url']) $elements[]=['type'=>'button','text'=>['type'=>'plain_text','text'=>'Original source'],'url'=>$item['source']['url']];
            $blocks[]=['type'=>'actions','elements'=>$elements];
        }
        if (count($blocks)>50) throw new DeliveryFailure('Alert exceeds Slack message limits with complete source notices. No message was sent.');
        // Slack screen readers use this plain fallback instead of the blocks.
        $fallback=$message['title']."\n".$message['notice'];
        foreach ($message['items'] as $item) {
            $fallback.="\n\n".$item['severity'].' · '.implode(', ',$item['cves']?:[$item['advisory']])."\n".$item['component'].' '.$item['version']."\nAsset: ".$item['asset']."\n".$item['url']."\n".app(SourceAttribution::class)->text($item['source']);
        }
        if (mb_strlen($fallback)>39000) throw new DeliveryFailure('Alert exceeds Slack message limits with complete source notices. No message was sent.');
        return ['text'=>str_replace(['&','<','>'],['&amp;','&lt;','&gt;'],$fallback),'mrkdwn'=>false,'unfurl_links'=>false,'unfurl_media'=>false,'blocks'=>$blocks];
    }
    public function teams(array $message): array
    {
        $body=[['type'=>'TextBlock','weight'=>'Bolder','size'=>'Large','text'=>$message['title'],'wrap'=>true],['type'=>'TextBlock','text'=>$message['notice'],'wrap'=>true]];
        foreach ($message['items'] as $item) {
            $text=$item['severity'].' · '.($item['kev']?'KEV: known exploited · ':'').implode(', ',$item['cves']?:[$item['advisory']])."\n".$item['component'].' '.$item['version']."\nAsset: ".$item['asset'];
            $body[]=['type'=>'TextBlock','text'=>str_replace(['[',']','*','_'],['\\[','\\]','\\*','\\_'],Str::limit($text,2500)),'wrap'=>true,'separator'=>true];
            $body[]=['type'=>'TextBlock','text'=>$this->teamsText(app(SourceAttribution::class)->text($item['source'])),'wrap'=>true];
            $actions=[['type'=>'Action.OpenUrl','title'=>'View finding','url'=>$item['url']]];
            if ($item['source']['url']) $actions[]=['type'=>'Action.OpenUrl','title'=>'Original source','url'=>$item['source']['url']];
            $body[]=['type'=>'ActionSet','actions'=>$actions];
        }
        $payload=['type'=>'message','attachments'=>[['contentType'=>'application/vnd.microsoft.card.adaptive','content'=>[
            '$schema'=>'http://adaptivecards.io/schemas/adaptive-card.json','type'=>'AdaptiveCard','version'=>'1.2','body'=>$body,
        ]]]];
        // Leave headroom below Teams' 28 KB limit. Never trim license wording to fit.
        if (strlen(json_encode($payload, JSON_THROW_ON_ERROR))>24000) throw new DeliveryFailure('Alert exceeds Teams message limits with complete source notices. No message was sent.');
        return $payload;
    }

    private function teamsText(string $text): string
    {
        return str_replace(['\\', '[', ']', '*', '_', '`', '<', '>'], ['\\\\', '\\[', '\\]', '\\*', '\\_', '\\`', '&lt;', '&gt;'], $text);
    }
}
