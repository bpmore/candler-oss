@extends('layouts.public')

@section('content')
<article class="public-document">
    <nav class="public-breadcrumbs" aria-label="Breadcrumb">
        <a href="/">Candler</a><span aria-hidden="true">/</span>
        @if (isset($page['comparison']))<a href="/compare">Comparisons</a><span aria-hidden="true">/</span>@endif
        <span aria-current="page">{{ $page['name'] ?? match($page['key']) { 'roadmap' => 'Roadmap', 'security' => 'Security & coverage', 'compare' => 'Comparisons', 'data-sources' => 'Data sources & licenses', default => 'How it works' } }}</span>
    </nav>
    <header class="public-document-header">
        <p class="home-eyebrow">{{ $page['eyebrow'] }}</p>
        <h1>{{ $page['heading'] }}</h1>
        <p class="public-lead">{{ $page['summary'] }}</p>
        @if (isset($page['comparison']))
            <p class="public-editorial">By Candler · Reviewed <time datetime="{{ config('marketing.reviewed_on') }}">{{ \Carbon\CarbonImmutable::parse(config('marketing.reviewed_on'))->format('F j, Y') }}</time></p>
        @endif
    </header>
    @if (isset($page['notice']))<p class="public-notice">{{ $page['notice'] }}</p>@endif

    @if (isset($page['comparison']))
        <section class="public-comparison" aria-labelledby="comparison-overview">
            <h2 id="comparison-overview">At a glance</h2>
            <p class="public-editorial">Current Candler scope, including the limited Dependabot preview, compared with the linked vendor documentation. This is an editorial comparison, not a performance test or a claim of partnership.</p>
            <div class="public-table-scroll" role="region" aria-label="Feature comparison table" tabindex="0">
                <table>
                    <caption class="sr-only">Candler compared with {{ $page['name'] }}</caption>
                    <thead><tr><th scope="col">What matters</th><th scope="col">Candler</th><th scope="col">{{ $page['name'] }}</th></tr></thead>
                    <tbody>@foreach ($page['rows'] as $row)<tr><th scope="row">{{ $row[0] }}</th><td>{{ $row[1] }}</td><td>{{ $row[2] }}</td></tr>@endforeach</tbody>
                </table>
            </div>
        </section>
    @endif

    <div class="public-sections {{ $page['key'] === 'roadmap' ? 'public-roadmap' : '' }}">
        @foreach ($page['sections'] as $section)
            <section class="public-content-section">
                @if (isset($section['status']))<p class="public-status">{{ $section['status'] }}</p>@endif
                <h2>{{ $section['heading'] }}</h2>
                <div class="public-prose">
                    @foreach ($section['paragraphs'] ?? [] as $paragraph)<p>{{ $paragraph }}</p>@endforeach
                    @if (isset($section['items']))<ul>@foreach ($section['items'] as $item)<li>{{ $item }}</li>@endforeach</ul>@endif
                </div>
            </section>
        @endforeach
    </div>

    @if ($page['key'] === 'compare')
        <div class="public-comparison-links">
            @foreach (config('comparisons') as $slug => $comparison)
                <section><h2><a href="/compare/{{ $slug }}">Candler vs {{ $comparison['name'] }} <span aria-hidden="true">↗</span></a></h2><p>{{ $comparison['summary'] }}</p></section>
            @endforeach
        </div>
    @endif

    @if (isset($page['faq']))
        <section class="public-faq" aria-labelledby="faq-heading">
            <h2 id="faq-heading">Common questions</h2>
            @foreach ($page['faq'] as $faq)<details><summary>{{ $faq['question'] }}</summary><p>{{ $faq['answer'] }}</p></details>@endforeach
        </section>
    @endif

    @if (isset($page['sources']))
        <section class="public-sources" aria-labelledby="sources-heading">
            <h2 id="sources-heading">{{ $page['key'] === 'data-sources' ? 'Source documentation and terms' : 'Sources and comparison notes' }}</h2>
            @if($page['key'] !== 'data-sources')<p>Vendor features and access terms can change. Confirm the current plan and supported inputs before deciding. Candler has not published a pricing comparison or a migration service here.</p>@endif
            <ul>@foreach ($page['sources'] as $source)<li><a href="{{ $source['url'] }}" rel="external">{{ $source['label'] }}</a></li>@endforeach</ul>
        </section>
    @endif

    <aside class="public-related" aria-labelledby="related-heading">
        <h2 id="related-heading">Keep exploring</h2>
        <nav aria-label="Related pages">
            <a href="/how-it-works">How Candler works</a><a href="/security">Security &amp; coverage</a><a href="/data-sources">Data sources &amp; licenses</a><a href="/roadmap">V1 and V2 roadmap</a>
            @if ($page['key'] !== 'compare')<a href="/compare">All comparisons</a>@endif
        </nav>
    </aside>
</article>
<section class="home-start" aria-labelledby="public-start-title">
    <div><p class="home-eyebrow">Your software. Your next step.</p><h2 id="public-start-title">Put known risk in view.</h2></div>
    <div class="home-start-actions">
        @if (Route::has('register'))<a class="home-button home-button-light" href="{{ route('register', [], false) }}">Create an account <span aria-hidden="true">↗</span></a>@endif
        <a href="{{ route('login', [], false) }}">Already have an account? Log in <span aria-hidden="true">→</span></a>
    </div>
</section>
@endsection
