@php($sourceCredit = app(\App\Sources\SourceAttribution::class)->forAdvisory($advisory))
<div class="source-attribution">
    <p><strong>Source: {{ $sourceCredit['name'] }}</strong>
        @if($sourceCredit['url']) · <a href="{{ $sourceCredit['url'] }}" target="_blank" rel="noopener noreferrer">Original source record</a>@endif
    </p>
    @if($sourceCredit['message'])<p class="ledger-note">{{ $sourceCredit['message'] }}</p>@endif
    @forelse($sourceCredit['notices'] as $sourceNotice)
        @if($sourceNotice['notice'])<p class="ledger-note">{{ $sourceNotice['notice'] }}</p>@endif
        @if($sourceNotice['license'])<p class="ledger-note source-license">{{ $sourceNotice['license'] }}</p>@endif
        @if($sourceNotice['license_url'])<p><a href="{{ $sourceNotice['license_url'] }}" target="_blank" rel="noopener noreferrer">Source license and terms</a></p>@endif
    @empty
        <p class="ledger-note">No license notice supplied in this record. Review the source terms.</p>
    @endforelse
    <p><a href="/data-sources">About Candler’s data sources and licenses</a></p>
</div>
