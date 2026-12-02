<?php
namespace Tests\Feature\Dependabot;

use App\Dependabot\ReportNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportNormalizerTest extends TestCase
{
    private function row(): array
    {
        return ['number'=>1,'state'=>'open','updated_at'=>'2026-10-29T12:00:00Z','dependency'=>[
            'package'=>['ecosystem'=>'npm','name'=>'lodash']], 'security_advisory'=>['ghsa_id'=>'GHSA-abcd-1234-efgh']];
    }
    public function test_missing_version_and_manifest_remain_unknown_and_key_order_is_irrelevant(): void
    {
        $normalizer=app(ReportNormalizer::class); $row=$this->row(); $first=$normalizer->normalize($row,'acme/repo');
        $row=array_reverse($row,true); $second=$normalizer->normalize($row,'acme/repo');
        $this->assertNull($first['version_requirement']); $this->assertNull($first['manifest_path']); $this->assertNull($first['source_url']);
        $this->assertSame($first['content_hash'],$second['content_hash']);
    }
    public static function invalid(): array
    {
        return [
            'null report'=>[null],
            'string number'=>[['number'=>'1']],
            'unknown state'=>[['state'=>'closed']],
            'missing timestamp'=>[['updated_at'=>null]],
            'invalid day'=>[['updated_at'=>'2026-02-30T12:00:00Z']],
            'unbounded timestamp'=>[['updated_at'=>'yesterday']],
            'unsafe link'=>[['html_url'=>'javascript:alert(1)']],
            'foreign repo link'=>[['html_url'=>'https://github.com/acme/other/security/dependabot/1']],
            'missing package'=>[['dependency'=>['package'=>null]]],
            'oversized evidence'=>[['description'=>str_repeat('x',66000)]],
        ];
    }
    #[DataProvider('invalid')]
    public function test_invalid_evidence_fails_instead_of_becoming_a_clean_result(?array $change): void
    {
        $row=$change===null ? null : array_replace($this->row(),$change);
        $this->expectException(\RuntimeException::class);
        app(ReportNormalizer::class)->normalize($row,'acme/repo');
    }
}
