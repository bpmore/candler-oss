<?php
namespace App\Findings;
use App\Models\{Advisory,Component};

final class AdvisoryDetails
{
    public function fixedVersions(Advisory $advisory,Component $component): array
    {
        $fixed=[];
        if ($advisory->source==='wordfence') foreach ($advisory->raw['software']??[] as $software) {
            if (($software['type']??null)!==substr($component->ecosystem,3) || strcasecmp($software['slug']??'',$component->name)!==0) continue;
            foreach ($software['patched_versions']??[] as $version) if (is_string($version) && $version!=='*') $fixed[]=$version;
        }
        if ($advisory->source==='osv') foreach ($advisory->raw['affected']??[] as $affected) {
            if (($affected['package']['ecosystem']??null)!==$component->ecosystem || ($affected['package']['name']??null)!==$component->name) continue;
            foreach ($affected['ranges']??[] as $range) {
                // Git commit fixes are not package release versions.
                if (!in_array($range['type']??null,['SEMVER','ECOSYSTEM'],true)) continue;
                foreach ($range['events']??[] as $event) if (is_string($event['fixed']??null)) $fixed[]=$event['fixed'];
            }
        }
        return array_values(array_unique($fixed));
    }
    public function references(Advisory $advisory): array
    {
        $links=[];
        foreach ($advisory->raw['references']??[] as $reference) {
            $url=is_array($reference)?($reference['url']??null):$reference;
            if (!is_string($url) || strlen($url)>4096) continue;
            $parts=parse_url($url);
            if (is_array($parts) && in_array($parts['scheme']??null,['https','http'],true) && isset($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])) $links[]=$url;
        }
        return array_values(array_unique($links));
    }
}
