<?php
namespace App\Http\Controllers;

use App\Alerts\Severity;
use App\Findings\FindingCatalog;
use App\Models\{Asset,Component,FeedSync};
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request,FindingCatalog $catalog)
    {
        $rows=$catalog->rows(activeAssetsOnly:true);
        $open=$rows->where('status','open');
        $severity=[];
        foreach (['Critical','High','Medium','Low','Unknown'] as $label) $severity[$label]=$open->filter(fn ($row)=>ucfirst(strtolower($row['severity']))===$label || ($label==='Unknown' && !in_array(ucfirst(strtolower($row['severity'])),['Critical','High','Medium','Low'],true)))->count();
        $components=Component::whereNull('removed_at')->whereHas('asset')->get(['id','check_status','ecosystem','version','checked_version','last_checked_at']);
        $counts=['matched'=>$components->where('check_status','matched')->count(),'clean'=>$components->where('check_status','clean')->count(),'not_checked'=>$components->whereNotIn('check_status',['matched','clean'])->count()];
        $assets=Asset::orderBy('name')->get();
        $assetRows=$open->groupBy(fn ($row)=>$row['finding']->component->asset_id)->map(fn ($group,$id)=>['asset'=>$assets->firstWhere('id',(int)$id),'count'=>$group->count()])->sortByDesc('count')->take(5);
        $oldest=$open->sortBy(fn ($row)=>$row['first_seen_at']->getTimestamp())->take(5);
        $catalog->loadSourceNotices($oldest);
        $feeds=[];
        foreach (['wordfence','kev'] as $source) $feeds[$source]=[
            'complete'=>FeedSync::where('source',$source)->where('status','success')->whereIn('mode',['cache','download'])->orderByDesc('data_as_of')->first(),
            'latest'=>FeedSync::where('source',$source)->latest('id')->first(),
            'download'=>FeedSync::where('source',$source)->where('mode','download')->whereIn('status',['success','failed','rate_limited'])->latest('id')->first(),
        ];
        $osv=$components->whereIn('ecosystem',['Packagist','npm'])->filter(fn ($c)=>in_array($c->check_status,['matched','clean'],true) && $c->checked_version===$c->version && $c->last_checked_at);
        return view('dashboard',compact('severity','counts','assets','assetRows','oldest','feeds')+[
            'openCount'=>$open->count(),'acknowledgedCount'=>$rows->where('status','acknowledged')->count(),
            'kevCount'=>$rows->where('kev',true)->where('affects_current_version',true)->where('status','!=','resolved')->count(),
            'unknownFindingCount'=>$rows->whereNull('affects_current_version')->whereIn('status',['open','acknowledged','ignored'])->count(),
            'osvLatest'=>$osv->max('last_checked_at'),'osvOldest'=>$osv->min('last_checked_at'),
            'scanErrors'=>$assets->where('last_scan_status','error'),
        ]);
    }
}
