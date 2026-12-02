<x-layouts::app title="Software inventory">
<div class="ledger">
    <header class="ledger-header"><div><p class="eyebrow">Candler / Inventory</p><h1>What your team runs.</h1><p>Exact versions. Known findings. Clear gaps.</p></div><span class="ledger-tag">WordPress + GitHub</span></header>
    @include('inventory.messages')
    <div class="ledger-section-heading"><h2>Assets</h2><span>{{ $assets->total() }} in this team</span></div>
    <div class="ledger-scroll"><table><caption class="sr-only">Assets and component check counts</caption><thead><tr><th scope="col">Asset</th><th scope="col">Matched</th><th scope="col">Clean</th><th scope="col">Not checked</th><th scope="col">Last scan</th></tr></thead><tbody>
    @forelse($assets as $asset)
        @php($counts=$asset->counts())
        <tr><th scope="row"><a href="{{ route('assets.show',['assetId'=>$asset->id]) }}">{{ $asset->name }}</a><small>{{ $asset->url }}</small></th><td>{{ $counts['matched'] }}</td><td>{{ $counts['clean'] }}</td><td>{{ $counts['not_checked'] }}@if(array_sum($counts)===0)<small>Not checked: no components</small>@endif</td><td>{{ str_replace('_',' ',$asset->last_scan_status) }}<small>{{ $asset->last_scan_error ?? $asset->last_scan_reason }}<br>{{ $asset->last_scanned_at?->diffForHumans() ?? 'Never checked' }}</small></td></tr>
    @empty
        <tr><td colspan="5">No sites yet. Add a site below to start.</td></tr>
    @endforelse
    </tbody></table></div>
    {{ $assets->links() }}
    <p class="ledger-note">Counts refer to components, not advisories. “Clean” means no known match in the checked catalog. It does not mean safe.</p>
    @if($canManage)
    @if($repositoryChoices->isNotEmpty())<section class="ledger-add"><h2>Add a connected repository</h2><form method="POST" action="{{ route('github.import') }}">@csrf<label for="repository">Repository</label><select id="repository" name="repository_id">@foreach($repositoryChoices as $repo)<option value="{{ $repo->id }}">{{ $repo->full_name }}</option>@endforeach</select><button type="submit">Add repository</button></form><p class="ledger-note">An admin can connect more repositories through Connect GitHub.</p></section>@endif
    <div class="ledger-forms">
        <section><p class="eyebrow">01 / Add inventory</p><h2>Add a WordPress site</h2><form method="POST" action="{{ route('assets.store') }}">@csrf
            <label for="site-name">Site name</label><input id="site-name" name="name" required maxlength="191" value="{{ old('name') }}" placeholder="Client website">
            <label for="site-url">Site URL</label><input id="site-url" name="url" type="url" required maxlength="2048" value="{{ old('url') }}" placeholder="https://example.com">
            <button type="submit">Add site <span aria-hidden="true">→</span></button>
        </form></section>
        <section><p class="eyebrow">02 / Bring a list</p><h2>Import components by CSV</h2><p>Create each site above first. The CSV’s asset name must match exactly one site in this team.</p><form method="POST" action="{{ route('assets.import') }}" enctype="multipart/form-data">@csrf
            <label for="csv">CSV file, up to 1 MB and 1,000 rows</label><input id="csv" name="csv" type="file" required accept=".csv,text/csv" aria-describedby="csv-help">
            <p id="csv-help" class="ledger-note">Columns: case_id, asset, ecosystem, slug, version, notes. Placeholder versions and non-WordPress rows are skipped. No sites or URLs are guessed.</p>
            <button type="submit">Import CSV <span aria-hidden="true">→</span></button>
        </form></section>
    </div>
    @else <p class="ledger-note">You can view inventory. Ask an owner, admin, or member to change it.</p> @endif
</div>
</x-layouts::app>
