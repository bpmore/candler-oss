<?php
namespace App\Dependabot;

use App\Matching\ResolvedVersion;
use App\Models\{Asset,Component,DependabotReport,DependabotRepository,Finding};
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/** Read-only comparison links, never a merge or a claim of equivalent affected versions. */
final class RelatedFindings
{
    public function for(Asset $asset,Collection $reports): array
    {
        $team=app(TenantContext::class)->id();
        if (!config('candler.dependabot.enabled') || $team===null || (int)$asset->team_id!==$team
            || !Asset::whereKey($asset->id)->where('type','github_repo')->exists()) return [];
        $parent=DependabotRepository::where('asset_id',$asset->id)->first();
        $valid=$reports->filter(fn ($r)=>$r instanceof DependabotReport && (int)$r->team_id===$team && (int)$r->dependabot_repository_id===$parent?->id);
        $components=Component::where('asset_id',$asset->id)->whereNull('removed_at')->whereIn('name',$valid->pluck('package_name')->unique())
            ->whereIn('ecosystem',['npm','Packagist'])->limit(2001)->get();
        $limited=$components->count()>2000;
        $findings=$limited ? collect() : Finding::whereIn('component_id',$components->pluck('id'))
            ->with('advisory:id,source,source_id,cve_ids,withdrawn_at')->limit(2001)->get(['id','component_id','advisory_id','affects_current_version','status','detected_version']);
        $limited=$limited || $findings->count()>2000;
        $result=[];
        foreach ($reports as $report) {
            if (!$valid->containsStrict($report)) { $result[$report->id]=['state'=>'unavailable','reason'=>'Comparison unavailable for this report.','links'=>[]];continue; }
            $entry=['state'=>'no_related','reason'=>'No related local finding is confirmed by these identities. This is not a clean result.','links'=>[]];
            if ($limited) { $entry['state']='limited';$entry['reason']='Too many local records for this comparison. Open the inventory separately.'; }
            elseif (!$this->rootManifest($report)) { $entry['state']='outside_coverage';$entry['reason']='This manifest is outside the supported root-lockfile comparison.'; }
            else {
                $ecosystem=$report->ecosystem==='composer'?'Packagist':'npm';
                $candidates=$components->where('ecosystem',$ecosystem)->where('name',$report->package_name)->values();
                if ($candidates->count()>1) { $entry['state']='ambiguous';$entry['reason']='Several local versions share this package name. No comparison link was selected.'; }
                elseif ($component=$candidates->first()) {
                    if ($component->status!=='matchable' || !ResolvedVersion::valid($component->version)) {
                        $entry['state']='version_unknown';$entry['reason']='The local package has no comparable exact version.';
                    } else {
                        $aliases=$this->aliases($report);
                        foreach ($findings->where('component_id',$component->id) as $finding) {
                            $advisory=$finding->advisory;
                            if (!$advisory) continue;
                            $local=$this->identifiers(array_merge([$advisory->source_id],$advisory->cve_ids??[]));
                            if (!array_intersect($aliases,$local)) continue;
                            $current=$component->checked_version===$component->version && in_array($component->check_status,['matched','clean'],true)
                                && !$advisory->withdrawn_at ? $finding->affects_current_version : null;
                            $comparison=$current===null ? 'Current local check not confirmed.' : ($current ? 'Local check: affected' : 'Local check: no current match');
                            if ($current!==null && (($current && $report->state!=='open') || (!$current && $report->state==='open'))) {
                                $comparison='GitHub state differs; review both sources.';
                            }
                            $localIdentifiers=$advisory->cve_ids ?: [$advisory->source.':'.$advisory->source_id];
                            $shared=array_values(array_filter($localIdentifiers,fn ($id)=>in_array(strtoupper($id),$aliases,true)));
                            $entry['links'][]=['identifier'=>$shared[0]??$localIdentifiers[0],'id'=>$finding->id,'version'=>$component->version,'decision'=>$finding->status,'comparison'=>$comparison];
                        }
                        if ($entry['links']) { $entry['state']='related';$entry['reason']='Shared package and advisory identity. Shared identity does not confirm the same affected version.'; }
                    }
                }
            }
            $result[$report->id]=$entry;
        }
        return $result;
    }
    private function rootManifest(DependabotReport $report): bool
    {
        return match ($report->ecosystem) {
            'npm'=>in_array($report->manifest_path,['package-lock.json','package.json'],true),
            'composer'=>in_array($report->manifest_path,['composer.lock','composer.json'],true),
            default=>false,
        };
    }
    private function aliases(DependabotReport $report): array
    {
        $advisory=$report->evidence['security_advisory']??[];
        $ids=[$report->ghsa_id,$advisory['cve_id']??null];
        foreach (is_array($advisory['identifiers']??null)?$advisory['identifiers']:[] as $identifier) {
            if (is_array($identifier)) $ids[]=$identifier['value']??null;
        }
        return $this->identifiers($ids);
    }
    private function identifiers(array $values): array
    {
        return array_values(array_unique(array_map('strtoupper',array_filter($values,fn ($value)=>is_string($value)
            && preg_match('/^(?:CVE-\d{4}-\d{4,}|GHSA-[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4})$/iD',$value)))));
    }
}
