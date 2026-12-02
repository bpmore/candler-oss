<x-layouts::app :title="'Dependabot preview: '.$asset->name">
<div class="ledger">
    <a class="ledger-back" href="{{ route('assets.show',['assetId'=>$asset->id]) }}">← Repository inventory</a>
    <header class="ledger-header"><div><p class="eyebrow">Candler / Dependabot preview</p><h1>{{ $asset->name }}</h1><p>Read GitHub reports alongside your inventory.</p></div></header>
    @include('inventory.messages')
    <div class="ledger-notice"><strong>Preview only. No alerts are sent.</strong><p>GitHub reports remain separate from Candler's version checks, finding decisions, and matched/clean counts. A version requirement is not proof of an installed exact version.</p></div>
    <section class="ledger-add"><h2>Import access</h2>
    <p>This optional preview reads Dependabot alerts only for this selected repository. It requires approved GitHub App Dependabot alerts read access. It does not change packages, create pull requests, or dismiss GitHub alerts.</p>
    <p><strong>Status:</strong> {{ !$available ? 'GitHub access unavailable. Earlier reports are history.' : ($preview?->enabled ? str_replace('_',' ',$preview->status) : 'Disabled') }}</p>
    <p>Last attempt: {{ $preview?->last_attempt_at ? $preview->last_attempt_at->utc()->format('Y-m-d H:i:s').' UTC' : 'Not attempted' }}.<br>Last complete import: {{ $preview?->last_success_at ? $preview->last_success_at->utc()->format('Y-m-d H:i:s').' UTC' : 'None' }}.</p>
    @if($preview?->last_error)<p role="status">{{ $preview->last_error }}</p>@endif
    <p>Manual refresh is available for this preview. A failed or incomplete import keeps earlier reports. Missing reports are marked unobserved, not fixed. An empty list does not mean the repository is safe.</p>
    @if($available)<form method="POST" action="{{ route('dependabot.update',['assetId'=>$asset->id]) }}">@csrf
        <button type="submit" name="action" value="{{ $preview?->enabled ? 'refresh' : 'enable' }}">{{ $preview?->enabled ? 'Refresh Dependabot preview' : 'Enable preview and import' }}</button>
    </form>@endif
    @if($preview?->enabled)<form method="POST" action="{{ route('dependabot.update',['assetId'=>$asset->id]) }}">@csrf<button class="secondary" type="submit" name="action" value="disable">Disable preview</button></form>@endif
    @if($preview?->enabled && $preview->last_success_at)
    <p><strong>Automatic refresh: {{ $preview->automatic_refresh ? 'On' : 'Off' }}</strong>. When on, refreshes are checked hourly and run about every 6 hours. They remain read-only and send no alerts.</p>
    @if($preview->automatic_refresh && $preview->status==='error')<p>Automatic refresh is paused after this failure. Check access and complete a successful manual refresh to resume.</p>@endif
    <form method="POST" action="{{ route('dependabot.update',['assetId'=>$asset->id]) }}">@csrf<button class="secondary" type="submit" name="action" value="{{ $preview->automatic_refresh ? 'automatic_off' : 'automatic_on' }}">{{ $preview->automatic_refresh ? 'Turn off automatic refresh' : 'Turn on automatic refresh' }}</button></form>
    @endif
    </section>
    <section><h2>GitHub source reports</h2>
    <p>GitHub fixed or dismissed states do not resolve an independent Candler match. Related findings are comparison links, not merged source records.</p>
    <div class="ledger-scroll"><table><caption class="sr-only">Imported Dependabot source reports</caption><thead><tr><th scope="col">Report</th><th scope="col">Dependency evidence</th><th scope="col">GitHub state</th></tr></thead><tbody>
    @forelse($reports as $report)
    <tr><th scope="row">{{ $report->ghsa_id }}<small>GitHub alert {{ $report->alert_number }} · {{ $report->severity ?? 'Severity not supplied' }}</small>
        @if($report->source_url)<a href="{{ $report->source_url }}" rel="noopener noreferrer">Original GitHub report</a>@endif
        <small>Source updated: {{ $report->source_updated_at->utc()->format('Y-m-d H:i:s') }} UTC</small>
    </th><td>{{ $report->package_name }}<small>{{ $report->ecosystem }}</small><p>Manifest: {{ $report->manifest_path ?? 'Not supplied' }}</p><p>Version requirement: {{ $report->version_requirement ?? 'Not supplied' }}</p>
    @php($comparison=$related[$report->id]??null)
    @if($comparison)<details><summary>Related Candler findings</summary><p>{{ $comparison['reason'] }}</p>
    @if(!$available || !$preview?->enabled || $preview->status!=='success' || !$report->seen_in_latest)<p>GitHub evidence is historical or not currently verified.</p>@endif
    @if($report->state==='dismissed' || $report->state==='auto_dismissed')<p>A GitHub dismissal does not mean the software is fixed.</p>@endif
    @if($comparison['links'])<ul>@foreach($comparison['links'] as $link)<li><a href="{{ route('findings.show',['findingId'=>$link['id'],'identifier'=>$link['identifier']]) }}">Open local finding</a> · Local version {{ $link['version'] }}<p>{{ $link['comparison'] }}</p><p>Candler decision: {{ $link['decision'] }}. No decision was changed by this comparison.</p></li>@endforeach</ul>@endif
    </details>@endif</td>
    <td>{{ str_replace('_',' ',$report->state) }}<small>{{ $available && $preview?->enabled && $preview->status==='success' && $report->seen_in_latest ? 'Observed in last complete import' : 'Historical or not currently verified' }}</small></td></tr>
    @empty<tr><td colspan="3">No imported reports. This is not a clean-check result.</td></tr>@endforelse
    </tbody></table></div>{{ $reports->links() }}
    </section>
    <section><h2>Recent imports</h2><ul>@forelse($imports as $run)<li>{{ $run->started_at->utc()->format('Y-m-d H:i:s') }} UTC · {{ match($run->origin) { 'manual'=>'Manual', 'automatic'=>'Automatic', default=>'Earlier run: origin not recorded' } }} · {{ $run->status }} · {{ $run->records }} reports</li>@empty<li>No import attempts.</li>@endforelse</ul></section>
</div>
</x-layouts::app>
