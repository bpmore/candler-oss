<?php
namespace App\Http\Controllers\GitHub;

use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\{Asset,AuditLog,DependabotImport,DependabotReport,DependabotRepository,GitHubConnection,GitHubRepository};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DependabotController extends Controller
{
    private function asset(Request $request,int $id): Asset
    {
        abort_unless(config('candler.dependabot.enabled'),404);
        abort_unless($request->user()->hasTeamPermission($request->user()->currentTeam,TeamPermission::ManageGitHub),403);
        return Asset::where('type','github_repo')->findOrFail($id);
    }
    public function show(Request $request,string $current_team,int $assetId)
    {
        $asset=$this->asset($request,$assetId);
        $preview=DependabotRepository::where('asset_id',$asset->id)->first();
        $available=GitHubConnection::whereKey($asset->github_connection_id)->where('status','active')->exists()
            && GitHubRepository::where('github_connection_id',$asset->github_connection_id)->where('repository_id',$asset->github_repo_id)->where('available',true)->exists();
        $reports=DependabotReport::where('dependabot_repository_id',$preview?->id??0)->orderBy('alert_number')->paginate(30);
        $imports=DependabotImport::where('dependabot_repository_id',$preview?->id??0)->latest('id')->limit(5)->get();
        $related=app(\App\Dependabot\RelatedFindings::class)->for($asset,$reports->getCollection());
        return view('github.dependabot',compact('asset','preview','available','reports','imports','related'));
    }
    public function update(Request $request,string $current_team,int $assetId)
    {
        $asset=$this->asset($request,$assetId);
        $data=$request->validate(['action'=>'required|in:enable,refresh,disable,automatic_on,automatic_off']);
        DB::transaction(function () use ($asset,$data) {
            // Lock the parent too, so two first enable requests cannot create two previews.
            Asset::whereKey($asset->id)->lockForUpdate()->firstOrFail();
            $preview=DependabotRepository::firstOrCreate(['asset_id'=>$asset->id]);
            $preview=DependabotRepository::lockForUpdate()->findOrFail($preview->id);
            if ($data['action']==='disable') {
                $preview->update(['enabled'=>false,'automatic_refresh'=>false,'revision'=>$preview->revision+1,'status'=>'disabled','last_error'=>null]);
                DependabotReport::where('dependabot_repository_id',$preview->id)->update(['seen_in_latest'=>false]);
            } elseif (in_array($data['action'],['automatic_on','automatic_off'],true)) {
                if ($data['action']==='automatic_on') abort_unless($preview->enabled && $preview->last_success_at,409);
                $preview->update(['automatic_refresh'=>$data['action']==='automatic_on']);
            } else {
                abort_unless(GitHubConnection::whereKey($asset->github_connection_id)->where('status','active')->exists(),409);
                abort_unless(GitHubRepository::where('github_connection_id',$asset->github_connection_id)->where('repository_id',$asset->github_repo_id)->where('available',true)->exists(),409);
                abort_if($data['action']==='refresh' && !$preview->enabled,409);
                if (!$preview->enabled) $preview->update(['enabled'=>true]);
                app(\App\Dependabot\PreviewRefresh::class)->request($preview);
            }
            AuditLog::record((int)$preview->team_id,'dependabot.'.$data['action'],$preview);
        });
        $message=match ($data['action']) {
            'disable'=>'Preview disabled. Earlier reports remain as history.',
            'automatic_on'=>'Automatic refresh enabled for this repository. No immediate import was requested.',
            'automatic_off'=>'Future automatic refreshes disabled. Manual refresh remains available.',
            default=>'Preview import queued. Refresh after the worker finishes. No alerts will be sent.',
        };
        return to_route('dependabot.show',['assetId'=>$asset->id])->with('message',$message);
    }
}
