<?php
namespace App\Http\Controllers;

use App\Enums\TeamPermission;
use App\Findings\{AdvisoryDetails,FindingCatalog,FindingWorkflow};
use App\Models\{Asset,FindingEvent,KevEntry};
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

class FindingController extends Controller
{
    public function index(Request $request,FindingCatalog $catalog)
    {
        $filters=$request->validate(['severity'=>'nullable|in:Critical,High,Medium,Low,Unknown','status'=>'nullable|in:all,open,acknowledged,ignored,resolved','kev'=>'nullable|in:all,yes,no','asset_id'=>'nullable|integer','page'=>'nullable|integer|min:1']);
        $status=$filters['status']??'open'; $kev=$filters['kev']??'all'; $assetId=isset($filters['asset_id'])?(int)$filters['asset_id']:null;
        if ($assetId) Asset::withTrashed()->findOrFail($assetId);
        $rows=$catalog->rows($assetId)->filter(fn ($row)=>($status==='all' || $row['status']===$status)
            && (!isset($filters['severity']) || ucfirst(strtolower($row['severity']))===$filters['severity'])
            && ($kev==='all' || $row['kev']===($kev==='yes')))->sortBy(fn ($row)=>$row['first_seen_at']->getTimestamp())->values();
        $page=(int)($filters['page']??1);
        $visible=$rows->forPage($page,30)->values();
        $catalog->loadSourceNotices($visible);
        $results=new LengthAwarePaginator($visible,$rows->count(),30,$page,['path'=>url()->current(),'query'=>$request->query()]);
        return view('findings.index',['rows'=>$results,'assets'=>Asset::withTrashed()->orderBy('name')->get(),'filters'=>$filters+['status'=>$status,'kev'=>$kev],'canManage'=>$request->user()->hasTeamPermission($request->user()->currentTeam,TeamPermission::ManageFindings)]);
    }
    public function show(Request $request,string $current_team,int $findingId,FindingCatalog $catalog,AdvisoryDetails $details)
    {
        $input=$request->validate(['identifier'=>'nullable|string|max:255']);
        $row=$catalog->group($findingId,$input['identifier']??null);
        foreach ($row['records'] as $record) Gate::authorize('view',$record);
        $ids=array_map(fn ($record)=>$record->id,$row['records']);
        $history=FindingEvent::whereIn('finding_id',$ids)->with('user:id,name')->orderByDesc('created_at')->orderByDesc('id')->paginate(40);
        $cveIds=collect($row['records'])->flatMap(fn ($f)=>$f->advisory->cve_ids)->unique()->all();
        return view('findings.show',compact('row','history','details')+[
            'kevEntries'=>KevEntry::whereIn('cve_id',$cveIds)->get(),
            'canManage'=>$request->user()->hasTeamPermission($request->user()->currentTeam,TeamPermission::ManageFindings),
        ]);
    }
    public function update(Request $request,string $current_team,int $findingId,FindingWorkflow $workflow)
    {
        $data=$request->validate(['identifier'=>'required|string|max:255','action'=>'required|in:acknowledge,ignore,reopen','reason'=>'nullable|string|max:2000']);
        $count=$workflow->apply($request->user(),[$findingId.'|'.$data['identifier']],$data['action'],$data['reason']??null);
        return back()->with('message',$count ? $count.' source report(s) updated.' : 'No eligible reports changed. Fixed or removed components must be checked again before reopening.');
    }
    public function bulk(Request $request,FindingWorkflow $workflow)
    {
        $data=$request->validate(['selections'=>'required|array|min:1|max:100','selections.*'=>'required|string|max:280']);
        $count=$workflow->apply($request->user(),$data['selections'],'acknowledge');
        return back()->with('message',$count.' source report(s) acknowledged.');
    }
}
