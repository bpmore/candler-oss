<x-layouts::app title="Findings"><div class="ledger">
<header class="ledger-header"><div><p class="eyebrow">Candler / Findings</p><h1>What needs attention.</h1><p>Known vulnerabilities, grouped by component and CVE.</p></div><a href="{{ route('dashboard') }}">Team overview →</a></header>
@include('inventory.messages')
<form method="GET" class="finding-filters" aria-label="Filter findings">
<div><label for="severity">Severity</label><select id="severity" name="severity"><option value="">All severities</option>@foreach(['Critical','High','Medium','Low','Unknown'] as $label)<option value="{{ $label }}" @selected(($filters['severity']??'')===$label)>{{ $label }}</option>@endforeach</select></div>
<div><label for="status">Status</label><select id="status" name="status">@foreach(['open'=>'Open','acknowledged'=>'Acknowledged','ignored'=>'Ignored','resolved'=>'Resolved','all'=>'All statuses'] as $value=>$label)<option value="{{ $value }}" @selected($filters['status']===$value)>{{ $label }}</option>@endforeach</select></div>
<div><label for="kev">KEV</label><select id="kev" name="kev">@foreach(['all'=>'All findings','yes'=>'Known exploited','no'=>'Not listed in KEV'] as $value=>$label)<option value="{{ $value }}" @selected($filters['kev']===$value)>{{ $label }}</option>@endforeach</select></div>
<div><label for="asset-id">Asset</label><select id="asset-id" name="asset_id"><option value="">All assets</option>@foreach($assets as $asset)<option value="{{ $asset->id }}" @selected((string)($filters['asset_id']??'')===(string)$asset->id)>{{ $asset->name }}{{ $asset->trashed()?' (removed)':'' }}</option>@endforeach</select></div>
<button type="submit">Apply filters</button></form>
<div class="ledger-section-heading"><h2>{{ $rows->total() }} finding(s)</h2><a href="{{ route('findings.index',['status'=>'all']) }}">View all statuses</a></div>
<p class="ledger-note">Severity uses the highest source rating. A pending or failed current check is shown explicitly. A status change applies to the underlying source reports, which may include other CVEs in the same advisory.</p>
@if($canManage)<form method="POST" action="{{ route('findings.bulk') }}">@csrf @endif
<div class="ledger-scroll"><table><caption class="sr-only">Filtered findings with source duplicates grouped</caption><thead><tr>@if($canManage)<th scope="col">Select</th>@endif<th scope="col">Finding</th><th scope="col">Component / asset</th><th scope="col">Severity</th><th scope="col">Status</th></tr></thead><tbody>
@forelse($rows as $row) @php($finding=$row['finding'])
<tr>@if($canManage)<td>@if($row['status']==='open' && $row['affects_current_version']!==false && !$finding->component->asset?->trashed())<label class="sr-only" for="finding-{{ $loop->index }}">Select {{ $row['id'] }} for {{ $finding->component->name }}</label><input style="width:auto" id="finding-{{ $loop->index }}" type="checkbox" name="selections[]" value="{{ $finding->id }}|{{ $row['id'] }}">@endif</td>@endif
<th scope="row"><a href="{{ route('findings.show',['findingId'=>$finding->id,'identifier'=>$row['id']]) }}">{{ $row['id'] }}</a><small>{{ $finding->advisory->title }} · {{ count($row['records']) }} source report(s)</small><details><summary>Sources and licenses</summary>@foreach($row['records'] as $sourceFinding) @include('findings.source-attribution', ['advisory' => $sourceFinding->advisory]) @endforeach</details></th>
<td>{{ $finding->component->name }} <span class="version">{{ $finding->component->version }}</span><small>{{ $finding->component->asset?->name ?? 'Removed asset' }}@if($finding->component->removed_at || $finding->component->asset?->trashed()) · Removed from inventory @endif</small></td>
<td>{{ $row['severity'] }}@if($row['kev'])<strong class="kev">KEV · known exploited</strong>@endif</td><td>{{ $row['status'] }}<small>{{ $row['affects_current_version']===null?'Current version not checked':($row['affects_current_version']?'Affects current version':'No longer affected / removed') }}</small></td></tr>
@empty<tr><td colspan="{{ $canManage?5:4 }}">No findings match these filters. Review Assets for unscanned or uncovered components.</td></tr>@endforelse
</tbody></table></div>
@if($canManage)<button type="submit">Acknowledge selected findings</button></form>@endif
{{ $rows->links() }}
</div></x-layouts::app>
