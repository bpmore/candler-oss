<?php
namespace App\Dependabot;

use Carbon\CarbonImmutable;
use RuntimeException;

final class ReportNormalizer
{
    public function normalize(mixed $row, string $repository): array
    {
        if (!is_array($row) || !is_int($row['number']??null) || $row['number']<1
            || !in_array($row['state']??null,['open','fixed','dismissed','auto_dismissed'],true)) {
            throw new RuntimeException('Invalid Dependabot report identity or state.');
        }
        $package=$row['dependency']['package']??null;
        $advisory=$row['security_advisory']??null;
        if (!is_array($package) || !is_array($advisory)) throw new RuntimeException('Incomplete Dependabot report.');
        foreach (['ecosystem','name'] as $key) $this->text($package[$key]??null,255,true);
        $ghsa=$this->text($advisory['ghsa_id']??null,255,true);
        if (!preg_match('/^GHSA-[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4}$/D',$ghsa)) throw new RuntimeException('Invalid advisory identity.');
        $time=$row['updated_at']??null;
        if (!is_string($time) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D',$time)) {
            throw new RuntimeException('Missing report timestamp.');
        }
        $updated=CarbonImmutable::parse($time)->utc();
        // Carbon can normalize an invalid calendar date; reject that instead of accepting invented time.
        if ($updated->setTimezone(CarbonImmutable::parse($time)->timezone)->format('Y-m-d\TH:i:s')!==substr($time,0,19)) {
            throw new RuntimeException('Invalid calendar date.');
        }
        $severity=$this->text($advisory['severity']??null,32);
        if ($severity!==null && !in_array($severity,['low','medium','high','critical'],true)) throw new RuntimeException('Unknown report severity.');
        $url=$row['html_url']??null;
        $expected='https://github.com/'.$repository.'/security/dependabot/'.$row['number'];
        if ($url!==null && $url!==$expected) throw new RuntimeException('Invalid report source link.');
        $raw=$this->canonical($row);
        $json=json_encode($raw,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if (strlen($json)>65536) throw new RuntimeException('Report exceeds preview size limit.');
        return [
            'alert_number'=>$row['number'],'state'=>$row['state'],'ecosystem'=>$package['ecosystem'],'package_name'=>$package['name'],
            'ghsa_id'=>$ghsa,'severity'=>$severity,'manifest_path'=>$this->text($row['dependency']['manifest_path']??null,4096),
            'version_requirement'=>$this->text($row['dependency']['version_requirement']??null,2048),
            'source_url'=>$url,'source_updated_at'=>$updated,'content_hash'=>hash('sha256',$json),'evidence'=>$raw,'seen_in_latest'=>true,
        ];
    }
    private function text(mixed $value, int $max, bool $required=false): ?string
    {
        if ($value===null && !$required) return null;
        if (!is_string($value) || trim($value)==='' || strlen($value)>$max || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)) {
            throw new RuntimeException('Invalid report field.');
        }
        return $value;
    }
    private function canonical(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value);
        foreach ($value as &$child) $child=$this->canonical($child);
        return $value;
    }
}
