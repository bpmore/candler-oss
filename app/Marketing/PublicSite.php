<?php

namespace App\Marketing;

/** An explicit catalog of public content. Never queries team or account models. */
final class PublicSite
{
    public function pages(): array
    {
        $pages = config('marketing.pages');
        foreach (config('comparisons') as $slug => $comparison) {
            $pages['compare/'.$slug] = $comparison + [
                'path' => '/compare/'.$slug,
                'heading' => 'Candler vs '.$comparison['name'],
                'eyebrow' => 'Candler / Comparisons',
                'comparison' => true,
            ];
        }

        return $pages;
    }

    public function page(string $key): array
    {
        $pages = $this->pages();
        abort_unless(isset($pages[$key]), 404);

        return $pages[$key] + ['key' => $key];
    }

    public function url(string $path = '/'): string
    {
        // The configured origin, never a visitor-supplied Host header or query string.
        return rtrim(config('app.url'), '/').($path === '/' ? '/' : $path);
    }

    public function markdownPath(array $page): string
    {
        return $page['path'] === '/' ? '/index.md' : $page['path'].'.md';
    }

    public function markdown(array $page): string
    {
        $lines = ['# '.$page['heading'], '', 'Source: '.$this->url($page['path']), '', $page['summary'], ''];
        if (isset($page['notice'])) $lines = [...$lines, $page['notice'], ''];
        if (isset($page['comparison'])) {
            $lines = [...$lines, 'Editorial comparison by Candler. Based on vendor documentation, not a hands-on benchmark. Last reviewed: '.config('marketing.reviewed_on').'. Plans and vendor access may change.', '', '| Topic | Candler | '.$page['name'].' |', '| --- | --- | --- |'];
            foreach ($page['rows'] as $row) $lines[] = '| '.implode(' | ', $row).' |';
            $lines[] = '';
        }
        foreach ($page['sections'] as $section) {
            $lines = [...$lines, '## '.$section['heading'], ''];
            if (isset($section['status'])) $lines = [...$lines, 'Status: '.$section['status'], ''];
            foreach ($section['paragraphs'] ?? [] as $paragraph) $lines = [...$lines, $paragraph, ''];
            foreach ($section['items'] ?? [] as $item) $lines[] = '- '.$item;
            $lines[] = '';
        }
        if (isset($page['faq'])) {
            $lines = [...$lines, '## Common questions', ''];
            foreach ($page['faq'] as $faq) $lines = [...$lines, '### '.$faq['question'], '', $faq['answer'], ''];
        }
        if ($page['path'] === '/compare') {
            $lines = [...$lines, '## Comparisons', ''];
            foreach (config('comparisons') as $slug => $comparison) $lines[] = '- [Candler vs '.$comparison['name'].']('.$this->url('/compare/'.$slug).'): '.$comparison['summary'];
        }
        if (isset($page['sources'])) {
            $lines = [...$lines, '## Sources', ''];
            foreach ($page['sources'] as $source) $lines[] = '- ['.$source['label'].']('.$source['url'].')';
        }
        $lines = [...$lines, '', '## More about Candler', '', '- [How Candler works]('.$this->url('/how-it-works').')', '- [Security and coverage]('.$this->url('/security').')', '- [Roadmap]('.$this->url('/roadmap').')', '- [Data sources and licenses]('.$this->url('/data-sources').')', ''];

        return implode("\n", $lines);
    }

    public function schema(array $page): array
    {
        $base = $this->url();
        $canonical = $this->url($page['path']);
        $graph = [
            ['@type' => 'WebSite', '@id' => $base.'#website', 'name' => 'Candler', 'url' => $base, 'inLanguage' => 'en'],
            ['@type' => 'WebPage', '@id' => $canonical.'#page', 'url' => $canonical, 'name' => $page['title'], 'description' => $page['description'], 'isPartOf' => ['@id' => $base.'#website'], 'inLanguage' => 'en'],
        ];
        if ($page['path'] === '/') {
            $graph[] = ['@type' => 'SoftwareApplication', '@id' => $base.'#software', 'name' => 'Candler', 'url' => $base, 'applicationCategory' => 'SecurityApplication', 'operatingSystem' => 'Web browser', 'description' => $page['summary']];
        } else {
            $crumbs = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Candler', 'item' => $base]];
            if (isset($page['comparison'])) $crumbs[] = ['@type' => 'ListItem', 'position' => 2, 'name' => 'Comparisons', 'item' => $this->url('/compare')];
            $crumbs[] = ['@type' => 'ListItem', 'position' => count($crumbs) + 1, 'name' => $page['heading'], 'item' => $canonical];
            $graph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => $crumbs];
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }
}
