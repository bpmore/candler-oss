<?php
namespace App\Http\Controllers\GitHub;

use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Inventory\{Inventory,FindingReconciler};
use App\Jobs\CompleteGitHubConnection;
use App\Models\{Asset,AuditLog,GitHubConnection,GitHubConnectionAttempt,GitHubRepository,Team};
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConnectionController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeTeam($request,$request->user()->currentTeam);
        return view('github.index',[
            'configured'=>$this->configured(),'connections'=>GitHubConnection::orderBy('account_login')->get(),
            'repositories'=>GitHubRepository::where('available',true)->whereIn('github_connection_id',GitHubConnection::where('status','active')->select('id'))->orderBy('full_name')->get(),
            'attempt'=>GitHubConnectionAttempt::where('user_id',$request->user()->id)->latest('id')->first(),
        ]);
    }
    public function start(Request $request)
    {
        $this->authorizeTeam($request,$request->user()->currentTeam);
        abort_unless($this->configured(),503,'GitHub App credentials are not configured.');
        $state=Str::random(64); $verifier=Str::random(64);
        GitHubConnectionAttempt::create(['user_id'=>$request->user()->id,'state_hash'=>hash('sha256',$state),'verifier'=>$verifier,'expires_at'=>now()->addMinutes(10)]);
        $request->session()->put('github_state_hash',hash('sha256',$state));
        return redirect()->away('https://github.com/login/oauth/authorize?'.http_build_query([
            'client_id'=>config('candler.github.client_id'),'redirect_uri'=>app(\App\GitHub\GitHubClient::class)->callbackUrl(),'state'=>$state,
            'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),'code_challenge_method'=>'S256',
        ],'', '&',PHP_QUERY_RFC3986));
    }
    public function callback(Request $request, TenantContext $context)
    {
        $state=$request->query('state'); $code=$request->query('code');
        abort_unless(is_string($state) && strlen($state)===64 && is_string($code) && $code!=='' && strlen($code)<=1024,400);
        $hash=hash('sha256',$state); $session=$request->session()->get('github_state_hash');
        abort_unless(is_string($session) && hash_equals($session,$hash),403);
        // Global lookup is restricted to both the authenticated user and unguessable state hash.
        $attempt=GitHubConnectionAttempt::withoutGlobalScope('tenant')->where('state_hash',$hash)->where('user_id',$request->user()->id)->firstOrFail();
        $team=Team::findOrFail($attempt->team_id); $this->authorizeTeam($request,$team);
        return $context->run($team->id,function () use ($request,$attempt,$code,$team) {
            DB::transaction(function () use ($attempt,$code) {
                $current=GitHubConnectionAttempt::lockForUpdate()->findOrFail($attempt->id);
                abort_unless($current->status==='authorizing' && $current->expires_at->isFuture(),409);
                $current->update(['code'=>$code,'status'=>'pending']);
                CompleteGitHubConnection::dispatch((int)$current->team_id,(int)$current->id)->afterCommit();
            });
            $request->session()->forget('github_state_hash');
            return to_route('github.index',['current_team'=>$team->slug])->with('message','GitHub authorization queued. Refresh this page after the worker finishes.');
        });
    }
    public function setup(Request $request)
    {
        // The installation callback is only navigation. Its supplied installation_id is never trusted.
        return to_route('github.index')->with('message','Installation saved on GitHub. Click Connect GitHub to verify your access and load repositories.');
    }
    public function import(Request $request, Inventory $inventory)
    {
        abort_unless($request->user()->hasTeamPermission($request->user()->currentTeam,TeamPermission::ManageAssets),403);
        $data=$request->validate(['repository_id'=>'required|integer']);
        $repo=GitHubRepository::where('available',true)->findOrFail($data['repository_id']);
        $connection=GitHubConnection::where('status','active')->findOrFail($repo->github_connection_id);
        $asset=DB::transaction(function () use ($repo,$connection,$inventory) {
            $asset=Asset::withTrashed()->firstOrCreate(['github_repo_id'=>$repo->repository_id],[
                'type'=>'github_repo','name'=>$repo->full_name,'url'=>'https://github.com/'.$repo->full_name,
                'github_repo_full_name'=>$repo->full_name,'github_installation_id'=>$connection->installation_id,
                'github_connection_id'=>$connection->id,'default_branch'=>$repo->default_branch,
            ]);
            if ($asset->trashed()) $asset->restore();
            $asset->update(['github_connection_id'=>$connection->id,'github_installation_id'=>$connection->installation_id,'github_repo_full_name'=>$repo->full_name,'default_branch'=>$repo->default_branch]);
            $inventory->locked($asset->id,fn ($current)=>$inventory->pending($current));
            return $asset;
        });
        return to_route('assets.show',['assetId'=>$asset->id])->with('message','Repository added. Lockfile import queued.');
    }
    public function disconnect(Request $request, string $current_team, int $connectionId, Inventory $inventory)
    {
        $this->authorizeTeam($request,$request->user()->currentTeam);
        $connection=GitHubConnection::findOrFail($connectionId);
        DB::transaction(function () use ($connection,$inventory) {
            $connection->update(['status'=>'disconnected']);
            foreach (Asset::where('github_connection_id',$connection->id)->get() as $asset) $inventory->locked($asset->id,function ($current) {
                $current->increment('inventory_revision');
                foreach ($current->activeComponents()->get() as $component) app(FindingReconciler::class)->error($component,'GitHub disconnected. Earlier findings were kept.');
                $current->update(['last_scan_status'=>'not_checked','last_scan_reason'=>'GitHub disconnected','last_scan_error'=>null]);
            });
            AuditLog::record($connection->team_id,'github.disconnected',$connection);
        });
        return back()->with('message','GitHub disconnected for this team. Existing inventory and finding history were kept.');
    }
    private function authorizeTeam(Request $request, Team $team): void
    {
        abort_unless($request->user()->hasTeamPermission($team,TeamPermission::ManageGitHub),403);
    }
    private function configured(): bool
    {
        foreach (['app_id','client_id','client_secret','webhook_secret'] as $key) {
            if (!filled(config('candler.github.'.$key))) {
                return false;
            }
        }
        return filled(config('candler.github.private_key')) || filled(config('candler.github.private_key_path'));
    }
}
