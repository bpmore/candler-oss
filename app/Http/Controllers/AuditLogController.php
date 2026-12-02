<?php
namespace App\Http\Controllers;
use App\Enums\TeamPermission;
use App\Logging\{RedactSecrets,ScrubSecrets};
use App\Models\AuditLog;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Monolog\{Level,LogRecord};
class AuditLogController extends Controller
{
    public function __invoke(Request $request)
    {
        abort_unless($request->user()->hasTeamPermission($request->user()->currentTeam,TeamPermission::ViewAuditLog),403);
        $data=$request->validate(['action'=>'nullable|string|max:100']);
        $base=AuditLog::where('team_id',app(TenantContext::class)->id());
        $actions=(clone $base)->distinct()->orderBy('action')->pluck('action');
        $entries=$base->when($data['action']??null,fn ($q,$action)=>$q->where('action',$action))->with('user:id,name')->latest('id')->paginate(40)->withQueryString();
        $redactor=new RedactSecrets(ScrubSecrets::knownSecrets());
        $safeDetails=fn ($details)=>$redactor(new LogRecord(new \DateTimeImmutable,'audit',Level::Info,'',(array)$details))->context;
        return view('audit-log',compact('entries','actions','safeDetails'));
    }
}
