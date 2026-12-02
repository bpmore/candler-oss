@extends('layouts.public')

@section('content')
<section class="home-hero" aria-labelledby="home-title">
    <div class="home-hero-copy">
        <p class="home-eyebrow">Software vulnerability tracking for teams</p>
        <h1 id="home-title">Know what runs.<br>See what needs<br><em>attention.</em></h1>
        <p class="home-intro">Keep WordPress plugins and GitHub dependencies in view. Candler checks their exact versions for known security flaws, so your team knows what to review next.</p>
        <div class="home-actions">
            @if (Route::has('register'))
                <a class="home-button" href="{{ route('register', [], false) }}">Create an account <span aria-hidden="true">↗</span></a>
            @endif
            <a class="home-text-link" href="#how-it-works">How Candler works <span aria-hidden="true">↓</span></a>
        </div>
    </div>
    <aside class="home-field-note" aria-labelledby="field-note-title">
        <div class="home-note-heading"><span class="home-eyebrow">The Candler view</span></div>
        <h2 id="field-note-title">Less guesswork.<br>A clearer record.</h2>
        <dl class="home-checks">
            <div><dt><span aria-hidden="true">01</span> What you run</dt><dd>A shared inventory of software and exact versions.</dd></div>
            <div><dt><span aria-hidden="true">02</span> What is known</dt><dd>Known vulnerabilities, source details, and reported fixes.</dd></div>
            <div><dt><span aria-hidden="true">03</span> What happens next</dt><dd>Team alerts, review decisions, and a history of changes.</dd></div>
        </dl>
        <p class="home-note-foot">Clear findings. Visible gaps. No promise of perfect safety.</p>
    </aside>
</section>

<section class="home-workflow" id="how-it-works" aria-labelledby="workflow-title">
    <div class="home-section-heading">
        <p class="home-eyebrow">From inventory to action</p>
        <h2 id="workflow-title">A shared view of known risk.</h2>
    </div>
    <div class="home-steps">
        <section>
            <span class="home-step-number" aria-hidden="true">01</span>
            <h3>Bring your software.</h3>
            <p>Add WordPress sites and their plugin versions by hand or CSV. Connect selected GitHub repositories to import exact dependency versions from their lockfiles.</p>
        </section>
        <section>
            <span class="home-step-number" aria-hidden="true">02</span>
            <h3>Understand the findings.</h3>
            <p>Review known vulnerabilities from Wordfence and OSV. See which are listed by CISA as actively exploited, alongside source details and reported fixed versions.</p>
        </section>
        <section>
            <span class="home-step-number" aria-hidden="true">03</span>
            <h3>Keep your team informed.</h3>
            <p>Send alerts to email, Slack, or Microsoft Teams. Acknowledge findings, record why you ignore one, and keep a history as software and findings change.</p>
        </section>
    </div>
</section>

<section class="home-boundaries" aria-labelledby="boundaries-title">
    <h2 id="boundaries-title">Know what was checked.<br>Know what was not.</h2>
    <div>
        <p>Candler checks known vulnerability records. A clean check means no known match in the checked source. It does not prove your software is safe.</p>
        <p>GitHub access is read-only. Candler checks root <code>composer.lock</code> and <code>package-lock.json</code> files without running repository code. Missing versions, failed checks, and gaps in coverage stay visible.</p>
    </div>
</section>

<section class="home-start" aria-labelledby="start-title">
    <div>
        <p class="home-eyebrow">Your software. Your next step.</p>
        <h2 id="start-title">Put known risk in view.</h2>
    </div>
    <div class="home-start-actions">
        @if (Route::has('register'))
            <a class="home-button home-button-light" href="{{ route('register', [], false) }}">Create an account <span aria-hidden="true">↗</span></a>
        @endif
        <a href="{{ route('login', [], false) }}">Already have an account? Log in <span aria-hidden="true">→</span></a>
    </div>
</section>
@endsection
