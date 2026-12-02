<?php

namespace Tests\Unit;

use App\Models\Advisory;
use App\Sources\SourceAttribution;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SourceAttributionTest extends TestCase
{
    private const ID = '0004db27-9ea6-4387-ab1d-b95558784ed9';

    public function test_source_notices_are_preserved_in_full_and_point_to_the_original_record(): void
    {
        $license = str_repeat('License wording must survive. ', 200)."\nFinal clause.";
        $advisory = new Advisory(['source' => 'wordfence', 'source_id' => self::ID, 'raw' => [
            'references' => ['https://www.wordfence.com/threat-intel/vulnerabilities/id/'.self::ID.'?source=api-prod'],
            'copyrights' => ['message' => 'Supplied message',
                'defiant' => ['notice' => 'Copyright Defiant fixture', 'license' => $license, 'license_url' => 'https://www.wordfence.com/wordfence-intelligence-terms-and-conditions/'],
                'mitre' => ['notice' => 'Copyright MITRE fixture', 'license' => 'MITRE license fixture', 'license_url' => 'https://www.cve.org/Legal/TermsOfUse'],
            ],
        ]]);
        $helper = new SourceAttribution;
        $source = $helper->forAdvisory($advisory);
        $this->assertSame($license, $source['notices'][0]['license']);
        $this->assertSame($advisory->raw['references'][0], $source['url']);
        $text = $helper->text($source);
        foreach ([$license, 'Copyright Defiant fixture', 'Copyright MITRE fixture', 'MITRE license fixture', 'Supplied message', $source['url']] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
    }

    #[DataProvider('unsafeLinks')]
    public function test_untrusted_license_links_never_become_clickable(string $url): void
    {
        $advisory = new Advisory(['source' => 'wordfence', 'source_id' => self::ID, 'raw' => [
            'link' => $url, 'copyrights' => ['defiant' => ['notice' => 'A notice', 'license' => 'The full license', 'license_url' => $url]],
        ]]);
        $source = (new SourceAttribution)->forAdvisory($advisory);
        $this->assertSame('https://www.wordfence.com/threat-intel/vulnerabilities/id/'.self::ID, $source['url']);
        $this->assertNull($source['notices'][0]['license_url']);
        $html = view('findings.source-attribution', compact('advisory'))->render();
        $this->assertStringNotContainsString('href="'.$url.'"', $html);
        $this->assertStringContainsString('The full license', $html);
    }

    public static function unsafeLinks(): array
    {
        return [['javascript:alert(1)'], ['data:text/html,unsafe'], ['https://user:secret@example.test/terms'], ["https://example.test/\nterms"], ['//example.test/terms'], ['https://example.test/"onclick="bad'], ['https://example.test/\\bad'], ['https://example.test/'.str_repeat('x', 2100)]];
    }

    public function test_lookalike_hosts_cannot_replace_the_wordfence_record_link(): void
    {
        $source = (new SourceAttribution)->forAdvisory(new Advisory(['source' => 'wordfence', 'source_id' => self::ID, 'raw' => [
            'references' => ['https://www.wordfence.com.evil.test/threat-intel/vulnerabilities/id/'.self::ID],
        ]]));
        $this->assertSame('https://www.wordfence.com/threat-intel/vulnerabilities/id/'.self::ID, $source['url']);
    }

    public function test_missing_malformed_and_osv_notices_do_not_invent_wordfence_or_mitre_licenses(): void
    {
        $helper = new SourceAttribution;
        foreach ([[], ['copyrights' => 'malformed'], ['copyrights' => ['defiant' => ['notice' => [], 'license' => false]]]] as $raw) {
            $source = $helper->forAdvisory(new Advisory(['source' => 'wordfence', 'source_id' => 'not-a-real-id', 'raw' => $raw]));
            $this->assertNull($source['url']);
            $this->assertSame([], $source['notices']);
            $this->assertStringContainsString('No license notice supplied', $helper->text($source));
        }
        $osv = $helper->forAdvisory(new Advisory(['source' => 'osv', 'source_id' => 'GHSA-abcd-1234-5678', 'raw' => []]));
        $this->assertSame('https://osv.dev/vulnerability/GHSA-abcd-1234-5678', $osv['url']);
        $this->assertStringNotContainsString('MITRE', $helper->text($osv));
        $this->assertStringNotContainsString('Defiant', $helper->text($osv));
    }

    public function test_supplied_html_is_displayed_as_text_and_never_executed(): void
    {
        $advisory = new Advisory(['source' => 'wordfence', 'source_id' => self::ID, 'raw' => ['copyrights' => [
            'defiant' => ['notice' => '<script>alert(1)</script>', 'license' => 'Text <img src=x onerror=alert(1)> & exact final clause'],
        ]]]);
        $html = view('findings.source-attribution', compact('advisory'))->render();
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&amp; exact final clause', $html);
    }
}
