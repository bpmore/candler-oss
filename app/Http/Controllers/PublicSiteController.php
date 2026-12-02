<?php

namespace App\Http\Controllers;

use App\Marketing\PublicSite;
use Illuminate\Http\Response;
use Illuminate\View\View;

final class PublicSiteController extends Controller
{
    public function __construct(private readonly PublicSite $site) {}

    public function page(string $page): View
    {
        return view('marketing.page', ['page' => $this->site->page($page)]);
    }

    public function comparison(string $competitor): View
    {
        return $this->page('compare/'.$competitor);
    }

    public function markdown(string $page): Response
    {
        $content = $this->site->page($page);

        return response($this->site->markdown($content), 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Link' => '<'.$this->site->url($content['path']).'>; rel="canonical", </llms.txt>; rel="describedby"',
        ]);
    }

    public function comparisonMarkdown(string $competitor): Response
    {
        return $this->markdown('compare/'.$competitor);
    }

    public function sitemap(): Response
    {
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"/>');
        foreach ($this->site->pages() as $page) {
            $url = $xml->addChild('url');
            $url->addChild('loc', htmlspecialchars($this->site->url($page['path']), ENT_XML1 | ENT_QUOTES, 'UTF-8'));
        }

        return response($xml->asXML(), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    public function llms(): Response
    {
        $lines = ['# Candler', '', '> WordPress and GitHub vulnerability tracking for teams. A shared inventory, known findings, review history, and email, Slack, and Microsoft Teams alerts.', '', config('marketing.status_summary').' A clean check is not proof that software is safe. This file describes public product information only.', '', '## Product and roadmap', ''];
        foreach ($this->site->pages() as $page) {
            $lines[] = '- ['.$page['title'].']('.$this->site->url($this->site->markdownPath($page)).'): '.$page['description'];
        }
        $lines = [...$lines, '', '## Full public reference', '', '- [Expanded Candler reference]('.$this->site->url('/llms-full.txt').'): Combined public product, roadmap, coverage, and comparison content.', ''];

        return response(implode("\n", $lines), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function llmsFull(): Response
    {
        $sections = ["# Candler: public product reference\n\n".config('marketing.status_summary')." Only public marketing content is included.\n"];
        foreach ($this->site->pages() as $page) $sections[] = $this->site->markdown($page);

        return response(implode("\n---\n\n", $sections), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
