<?php
namespace Tests\Unit\Lockfiles;

use App\Inventory\Lockfiles\LockfileParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class LockfileParserTest extends TestCase
{
    public function test_no_lockfile_is_distinct_from_empty_dependencies(): void
    {
        $parser=new LockfileParser;
        $this->assertSame(['has_lockfile'=>false,'components'=>[]],$parser->parse(null,null));
        $this->assertSame(['has_lockfile'=>true,'components'=>[]],$parser->parse('{"packages":[],"packages-dev":[]}',null));
        $this->assertSame(['has_lockfile'=>true,'components'=>[]],$parser->parse(null,'{"lockfileVersion":3,"packages":{}}'));
    }
    public function test_composer_runtime_dev_and_unmatchable_versions(): void
    {
        $rows=(new LockfileParser)->parse(json_encode(['packages'=>[['name'=>'vendor/runtime','version'=>'v1.2.3']], 'packages-dev'=>[['name'=>'vendor/dev','version'=>'dev-main'],['name'=>'vendor/hash','version'=>str_repeat('a',40)]]]),null)['components'];
        $this->assertSame('Packagist',$rows[0]['ecosystem']); $this->assertSame('v1.2.3',$rows[0]['version']);
        $this->assertFalse($rows[0]['is_dev']); $this->assertTrue($rows[1]['is_dev']);
        $this->assertSame('matchable',$rows[0]['status']);
        $this->assertSame('unmatchable',$rows[1]['status']); $this->assertSame('unmatchable',$rows[2]['status']);
    }
    #[DataProvider('modernVersions')]
    public function test_npm_modern_packages_names_aliases_dev_flags_and_deduplication(int $version): void
    {
        $lock=['lockfileVersion'=>$version,'packages'=>[
            ''=>['name'=>'root','version'=>'1.0.0'],
            'node_modules/foo'=>['version'=>'1.0.0','dev'=>true],
            'node_modules/other/node_modules/foo'=>['version'=>'1.0.0'],
            'node_modules/@scope/pkg'=>['version'=>'2.0.0','dev'=>true],
            'node_modules/alias'=>['name'=>'real-name','version'=>'3.0.0'],
            'node_modules/foo/node_modules/foo'=>['version'=>'0.1.0'],
        ]];
        $rows=(new LockfileParser)->parse(null,json_encode($lock))['components'];
        $this->assertCount(4,$rows); $this->assertSame('foo',$rows[0]['name']); $this->assertFalse($rows[0]['is_dev']);
        $this->assertSame('@scope/pkg',$rows[1]['name']); $this->assertTrue($rows[1]['is_dev']);
        $this->assertSame('real-name',$rows[2]['name']); $this->assertSame('0.1.0',$rows[3]['version']);
    }
    public static function modernVersions(): array { return [[2],[3]]; }
    public function test_npm_v1_recursive_dependencies_and_aliases(): void
    {
        $json='{"lockfileVersion":1,"dependencies":{"parent":{"version":"1.0.0","dev":true,"dependencies":{"@scope/child":{"version":"2.0.0"}}},"alias":{"version":"npm:real-name@3.0.0"}}}';
        $rows=(new LockfileParser)->parse(null,$json)['components'];
        $this->assertCount(3,$rows); $this->assertSame('@scope/child',$rows[1]['name']);
        $this->assertTrue($rows[1]['is_dev']); $this->assertSame('real-name',$rows[2]['name']); $this->assertSame('3.0.0',$rows[2]['version']);
    }
    public function test_local_links_and_git_sources_are_never_clean_candidates(): void
    {
        $json='{"lockfileVersion":3,"packages":{"":{"name":"root"},"node_modules/link":{"link":true,"resolved":"packages/link"},"packages/link":{"name":"link","version":"1.2.3"},"node_modules/git":{"version":"1.2.3","resolved":"git+https://example.test/repo.git"}}}';
        $rows=(new LockfileParser)->parse(null,$json)['components'];
        $this->assertCount(3,$rows);
        foreach ($rows as $row) { $this->assertSame('unmatchable',$row['status']); $this->assertNotEmpty($row['unmatchable_reason']); }
    }
    #[DataProvider('badLocks')]
    public function test_invalid_files_raise_errors_instead_of_empty_inventory(?string $composer, ?string $npm): void
    {
        $this->expectException(RuntimeException::class);
        (new LockfileParser)->parse($composer,$npm);
    }
    public static function badLocks(): array
    {
        return [['{',null],['[]',null],['{}',null],['{"packages":{}}',null],['{"packages":[null]}',null],['{"packages":[{"name":"bad"}]}',null],
            [null,'{}'],[null,'{"lockfileVersion":4,"packages":{}}'],[null,'{"lockfileVersion":3,"packages":[]}'],
            [null,'{"lockfileVersion":3,"packages":{"node_modules/x":null}}'],[null,'{"lockfileVersion":1,"dependencies":[]}'],
            [null,'{"lockfileVersion":1,"dependencies":{"x":{"version":"1.0.0","dev":"true"}}}']];
    }
    public function test_exact_versions_do_not_accept_manifest_ranges_or_git_references(): void
    {
        $packages=[];
        foreach (['^1.2.3','~1.2.3','latest','*','1.x','dev-main',str_repeat('1',40)] as $i=>$value) $packages[]=['name'=>'vendor/pkg'.$i,'version'=>$value];
        $rows=(new LockfileParser)->parse(json_encode(['packages'=>$packages]),null)['components'];
        foreach ($rows as $row) $this->assertSame('unmatchable',$row['status']);
    }
    public function test_large_files_and_non_objects_are_rejected_without_guessing(): void
    {
        $this->expectException(RuntimeException::class);
        (new LockfileParser)->parse(str_repeat(' ',10*1024*1024+1),null);
    }

}
