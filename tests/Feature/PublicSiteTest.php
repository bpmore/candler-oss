<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicSiteTest extends TestCase
{
    use RefreshDatabase;

    private const PATHS = ['/', '/roadmap', '/how-it-works', '/security', '/data-sources', '/compare',
        '/compare/dependabot', '/compare/snyk', '/compare/patchstack',
        '/compare/wordfence-central', '/compare/dependency-track'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://candler.app']);
        Http::preventStrayRequests();
    }

    public function test_public_pages_have_unique_metadata_safe_canonicals_and_working_discovery_links(): void
    {
        $titles = $descriptions = [];
        foreach (self::PATHS as $path) {
            $response = $this->withHeaders(['Host' => 'untrusted.example'])->get($path.'?utm_source=test')->assertOk();
            $response->assertDontSee('untrusted.example');
            $this->assertFalse($response->headers->has('X-Robots-Tag'));
            $dom = new \DOMDocument;
            @$dom->loadHTML($response->getContent());
            $xpath = new \DOMXPath($dom);
            $this->assertSame(1, $xpath->query('//h1')->length);
            $this->assertSame(1, $xpath->query('//main[@id="main-content" and @tabindex="-1"]')->length);
            $title = $xpath->evaluate('string(//title)');
            $description = $xpath->evaluate('string(//meta[@name="description"]/@content)');
            $this->assertNotEmpty($description);
            $this->assertNotContains($title, $titles);
            $this->assertNotContains($description, $descriptions);
            $titles[] = $title;
            $descriptions[] = $description;
            $canonical = 'https://candler.app'.$path;
            $this->assertSame($canonical, $xpath->evaluate('string(//link[@rel="canonical"]/@href)'));
            $this->assertSame($canonical, $xpath->evaluate('string(//meta[@property="og:url"]/@content)'));
            $this->assertSame('https://candler.app/images/candler-social.png', $xpath->evaluate('string(//meta[@property="og:image"]/@content)'));
            $schema = json_decode($xpath->evaluate('string(//script[@type="application/ld+json"])'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('https://schema.org', $schema['@context']);
            $this->assertSame($canonical, $schema['@graph'][1]['url']);
            $this->assertStringNotContainsString('untrusted.example', json_encode($schema));
            $response->assertSee('href="/roadmap"', false)->assertSee('href="/compare"', false);
            $this->get($xpath->evaluate('string(//link[@rel="alternate" and @type="text/markdown"]/@href)'))->assertOk()
                ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8');
        }
        Http::assertNothingSent();
    }

    public function test_sitemap_is_valid_xml_and_lists_only_the_explicit_public_pages(): void
    {
        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);
        $urls = array_map('strval', $xml->xpath('//*[local-name()="loc"]'));
        $expected = array_map(fn ($path) => 'https://candler.app'.$path, self::PATHS);
        $this->assertEqualsCanonicalizing($expected, $urls);
        foreach ($urls as $url) $this->get(parse_url($url, PHP_URL_PATH))->assertOk();
        $this->assertFileExists(public_path('images/candler-social.png'));
        $this->assertSame([1200, 630], array_slice(getimagesize(public_path('images/candler-social.png')), 0, 2));
        $robots = file_get_contents(public_path('robots.txt'));
        $this->assertStringContainsString('Sitemap: https://candler.app/sitemap.xml', $robots);
        $this->assertStringNotContainsString('Disallow: /roadmap', $robots);
        $this->assertStringNotContainsString('Disallow: /compare', $robots);
    }

    public function test_ai_references_have_real_public_links_and_never_include_private_account_or_integration_data(): void
    {
        $owner = User::factory()->withTwoFactor()->create(['email' => 'private-owner@example.invalid', 'name' => 'Private owner sentinel']);
        config(['candler.github.webhook_secret' => 'private-webhook-sentinel']);
        $index = $this->actingAs($owner)->get('/llms.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $full = $this->get('/llms-full.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        foreach ([$index, $full] as $response) {
            $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            $response->assertDontSee('private-owner@example.invalid')->assertDontSee('Private owner sentinel')->assertDontSee('private-webhook-sentinel');
        }
        preg_match_all('/\]\((https:\/\/candler\.app[^)]+)\)/', $index->getContent(), $matches);
        $this->assertCount(count(self::PATHS) + 1, $matches[1]);
        foreach ($matches[1] as $url) $this->get(parse_url($url, PHP_URL_PATH))->assertOk();
        $full->assertSee('Available / V2.0 preview')->assertSee('No release dates are committed.')
            ->assertSee('Optional read-only preview for selected repositories.')->assertSee('does not prove software is safe');
        Http::assertNothingSent();
    }

    public function test_data_sources_page_is_public_linked_and_in_both_ai_references(): void
    {
        $response=$this->get('/data-sources')->assertOk()
            ->assertSee('Wordfence Intelligence')->assertSee('OSV and its original sources')
            ->assertSee('CISA Known Exploited Vulnerabilities')->assertSee('MITRE')
            ->assertSee('https://www.wordfence.com/wordfence-intelligence-terms-and-conditions/',false);
        $this->assertFalse($response->headers->has('X-Robots-Tag'));
        $this->get('/')->assertSee('href="/data-sources"',false);
        $this->get('/data-sources.md')->assertOk()->assertSee('Data sources and licenses');
        $this->get('/llms.txt')->assertSee('/data-sources.md');
        $this->get('/llms-full.txt')->assertSee('Know where each finding comes from.');
        $this->get('/sitemap.xml')->assertSee('https://candler.app/data-sources',false);
    }

    public function test_account_private_and_unknown_pages_are_not_indexable(): void
    {
        foreach (['/login', '/register', '/forgot-password'] as $path) {
            $this->get($path)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        // A real 404 excludes missing URLs without requiring route middleware to run.
        foreach (['/not-a-public-page', '/compare/unknown', '/compare/unknown.md'] as $path) {
            $this->get($path)->assertNotFound();
        }
        $owner = User::factory()->withTwoFactor()->create();
        $this->actingAs($owner)->get(route('dashboard'))->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/')->assertOk()->assertDontSee($owner->email);
    }
    public function test_public_status_distinguishes_shipped_preview_from_planned_integrations(): void
    {
        foreach (['/roadmap','/roadmap.md','/llms-full.txt'] as $path) {
            $this->get($path)->assertOk()->assertSee('Dependabot read-only preview')
                ->assertSee('The preview sends no alerts.')
                ->assertDontSee('V2 work starts after V1 passes its remaining checks.');
        }
        $this->get('/compare/dependabot')->assertSee('Optional read-only preview for selected repositories.')
            ->assertDontSee('Does not import Dependabot alerts in V1.');
        $this->get('/how-it-works')->assertSee('Patchstack, Snyk, and Dependency-Track remain planned');
        $this->get('/data-sources')->assertSee('GitHub Dependabot preview');
        $summary=config('marketing.status_summary');$this->assertIsString($summary);
        foreach (['/','/llms.txt','/llms-full.txt'] as $path) $this->get($path)->assertSee($summary);
        Http::assertNothingSent();
    }
}
