<?php
namespace App\Http\Controllers\Inventory;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Inventory\{FindingRows,Inventory};
use App\Models\{Asset,FeedSync,Finding};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AssetController extends Controller
{
    public function index(Request $request)
    {
        return view('inventory.index',['assets'=>Asset::orderBy('name')->paginate(30),'canManage'=>$this->canManage($request),'repositoryChoices'=>\App\Models\GitHubRepository::where('available',true)->whereIn('github_connection_id',\App\Models\GitHubConnection::where('status','active')->select('id'))->orderBy('full_name')->get()]);
    }
    public function store(Request $request, Inventory $inventory)
    {
        $this->manage($request);
        $data=$request->validate(['name'=>'required|string|max:191','url'=>'required|url:http,https|max:2048']);
        $asset=$inventory->createSite($data);
        return to_route('assets.show',['assetId'=>$asset->id])->with('message','Site added. Add exact component versions to check it.');
    }
    public function show(Request $request, string $current_team, int $assetId, FindingRows $rows)
    {
        $asset=Asset::findOrFail($assetId); Gate::authorize('view',$asset);
        $status=$request->query('status','all');
        abort_unless(in_array($status,['all','matched','clean','not_checked','error','pending'],true),422);
        $components=$asset->activeComponents()->when($status !== 'all',fn ($q)=>$q->where('check_status',$status))->orderBy('name')->paginate(50)->withQueryString();
        $findings=Finding::whereIn('component_id',$asset->components()->select('id'))->with(['advisory','component'])->orderByDesc('kev')->orderBy('id')->get();
        $feeds=[];
        foreach (['wordfence','kev'] as $source) $feeds[$source]=[
            'success'=>FeedSync::where('source',$source)->where('status','success')->latest('finished_at')->first(),
            'latest'=>FeedSync::where('source',$source)->latest('started_at')->latest('id')->first(),
        ];
        return view('inventory.show',compact('asset','components','feeds')+['findingRows'=>$rows->for($findings,array_fill_keys(\App\Models\KevEntry::pluck('cve_id')->all(),true)),'canManage'=>$this->canManage($request),'status'=>$status]);
    }
    public function addComponent(Request $request, string $current_team, int $assetId, Inventory $inventory)
    {
        $asset=Asset::findOrFail($assetId); Gate::authorize('update',$asset);
        $inventory->component($assetId,$request->validate(Inventory::componentRules()));
        return back()->with('message','Component saved. Check queued.');
    }
    public function updateComponent(Request $request, string $current_team, int $assetId, int $componentId, Inventory $inventory)
    {
        $asset=Asset::findOrFail($assetId); Gate::authorize('update',$asset);
        abort_unless($asset->type==='wordpress_site',422);
        $component=$asset->activeComponents()->findOrFail($componentId);
        $data=$request->validate(['version'=>'required|string|max:191']);
        $inventory->component($assetId,['ecosystem'=>$component->ecosystem,'name'=>$component->name]+$data,$componentId);
        return back()->with('message','Version saved. Check queued.');
    }
    public function removeComponent(Request $request, string $current_team, int $assetId, int $componentId, Inventory $inventory)
    {
        $asset=Asset::findOrFail($assetId); Gate::authorize('update',$asset);
        abort_unless($asset->type==='wordpress_site',422);
        $inventory->removeComponent($assetId,$componentId);
        return back()->with('message','Component removed. Old findings remain in history.');
    }
    public function destroy(Request $request, string $current_team, int $assetId, Inventory $inventory)
    {
        $asset=Asset::findOrFail($assetId); Gate::authorize('delete',$asset);
        $inventory->removeAsset($assetId);
        return to_route('assets.index')->with('message','Site removed.');
    }
    public function scan(Request $request, string $current_team, int $assetId, Inventory $inventory)
    {
        $asset=Asset::findOrFail($assetId); Gate::authorize('update',$asset);
        $inventory->locked($assetId,fn ($asset)=>$inventory->pending($asset));
        return back()->with('message','Check queued.');
    }
    public function import(Request $request, Inventory $inventory)
    {
        $this->manage($request);
        $request->validate(['csv'=>'required|file|max:1024']);
        $rows=$inventory->importCsv($request->file('csv')->getRealPath());
        return to_route('assets.index')->with('importRows',$rows)->with('message','CSV processed. Imported components are queued for checking.');
    }
    private function canManage(Request $request): bool
    {
        return $request->user()->hasTeamPermission($request->user()->currentTeam,TeamPermission::ManageAssets);
    }
    private function manage(Request $request): void { abort_unless($this->canManage($request),403); }
}
