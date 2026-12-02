<x-layouts::app title="Connect GitHub">
<div class="ledger">
<header class="ledger-header"><div><p class="eyebrow">Candler / Connections</p><h1>Connect your repositories.</h1><p>Read-only access. Exact locked versions. No repository code is run.</p></div></header>
@include('inventory.messages')
@if(!$configured)<div class="ledger-error" role="status"><strong>GitHub App is not configured.</strong><p>Ask the Candler operator to follow GITHUB_SETUP.md and add the App credentials. No connection has been made.</p></div>
@else
<section class="ledger-add"><h2>Authorize repository access</h2><p>Connect GitHub to verify which App installations and repositories you can access. Refresh access here after adding repositories to the App.</p><form method="POST" action="{{ route('github.start') }}">@csrf<button type="submit">Connect GitHub</button></form></section>
@endif
@if($attempt)<section class="ledger-notice" aria-label="Connection result"><strong>Latest connection: {{ str_replace('_',' ',$attempt->status) }}</strong><p>{{ $attempt->error }}</p>@if($attempt->status==='pending')<p>Waiting for the queue worker. <a href="{{ route('github.index') }}">Refresh status</a></p>@endif
@if($attempt->app_slug)<p><a href="https://github.com/apps/{{ $attempt->app_slug }}/installations/new">Install Candler on selected repositories</a></p><p>After installing, click Connect GitHub again to load your repository choices.</p>@endif</section>@endif
<div class="ledger-section-heading"><h2>Installations</h2></div><div class="ledger-scroll"><table><caption class="sr-only">GitHub installations connected to this team</caption><thead><tr><th scope="col">Account</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead><tbody>
@forelse($connections as $connection)<tr><th scope="row">{{ $connection->account_login }}</th><td>{{ $connection->status }}<small>{{ $connection->last_error }}</small></td><td>@if($connection->status!=='disconnected')<form method="POST" action="{{ route('github.disconnect',['connectionId'=>$connection->id]) }}">@csrf @method('DELETE')<button class="secondary" type="submit">Disconnect {{ $connection->account_login }}</button></form>@endif</td></tr>@empty<tr><td colspan="3">No verified installation yet.</td></tr>@endforelse
</tbody></table></div>
<section class="ledger-add"><h2>Add a repository</h2><p>Only repositories verified through your GitHub authorization appear here.</p>@if($repositories->isNotEmpty())<form method="POST" action="{{ route('github.import') }}">@csrf<label for="repository">Repository</label><select name="repository_id" id="repository" required>@foreach($repositories as $repo)<option value="{{ $repo->id }}">{{ $repo->full_name }}</option>@endforeach</select><button type="submit">Add repository</button></form>@else<p>No repositories available. Install the App, select repositories, and connect again.</p>@endif</section>
<p class="ledger-note">Only composer.lock and package-lock.json at the repository root are checked. Nested lockfiles, other lockfiles, and manifest version ranges are not checked. Disconnecting preserves inventory and findings but marks their current check as unavailable.</p>
</div>
</x-layouts::app>
