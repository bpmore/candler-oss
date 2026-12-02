<?php
namespace App\Http\Controllers;

use App\Alerts\{AlertPlanner,WebhookDestination};
use App\Enums\TeamPermission;
use App\Models\{AlertChannel,AlertRule,AuditLog,NotificationLog};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AlertSettingsController extends Controller
{
    private function authorizeTeam(Request $request): void
    {
        abort_unless($request->user()->hasTeamPermission($request->user()->currentTeam,TeamPermission::ManageAlerts),403);
    }
    public function index(Request $request)
    {
        $this->authorizeTeam($request);
        return view('alerts.settings',[
            'channels'=>AlertChannel::orderBy('name')->get(),'rule'=>AlertRule::first(),
            'members'=>$request->user()->currentTeam->members()->orderBy('name')->get(),
            'logs'=>NotificationLog::latest('id')->paginate(30),
            'mailReady'=>!in_array(config('mail.mailers.'.config('mail.default').'.transport'),['log','array','failover','roundrobin',null],true),
        ]);
    }
    public function store(Request $request)
    {
        $this->authorizeTeam($request);
        $data=$request->validate(['type'=>'required|in:email,slack,teams','name'=>'required|string|max:100']);
        $config=$this->channelConfig($request,$data['type']);
        DB::transaction(function () use ($data,$config) {
            $channel=AlertChannel::create($data+['config'=>$config]);
            AuditLog::record($channel->team_id,'alert_channel.added',$channel,['type'=>$channel->type]);
        });
        return to_route('alerts.index')->with('message','Channel saved. Use Send test to check delivery.');
    }
    public function update(Request $request,string $current_team,int $channelId)
    {
        $this->authorizeTeam($request); $channel=AlertChannel::findOrFail($channelId);
        $data=$request->validate(['name'=>'required|string|max:100']);
        $config=$this->channelConfig($request,$channel->type,$channel->config);
        DB::transaction(function () use ($channel,$data,$config) {
            $channel->update($data+['config'=>$config,'revision'=>$channel->revision+1,'verified_at'=>null,'last_error'=>null]);
            AuditLog::record($channel->team_id,'alert_channel.changed',$channel,['type'=>$channel->type]);
        });
        return back()->with('message','Channel updated. Send a new test to verify it.');
    }
    public function destroy(Request $request,string $current_team,int $channelId)
    {
        $this->authorizeTeam($request); $channel=AlertChannel::findOrFail($channelId);
        DB::transaction(function () use ($channel) {
            $channel->delete(); AuditLog::record($channel->team_id,'alert_channel.removed',$channel,['type'=>$channel->type]);
        });
        return back()->with('message','Channel removed. Its delivery history is kept.');
    }
    public function test(Request $request,string $current_team,int $channelId,AlertPlanner $planner)
    {
        $this->authorizeTeam($request); $channel=AlertChannel::findOrFail($channelId);
        $planner->test($channel);
        return back()->with('message','Test queued. Refresh this page after the alerts worker finishes, then confirm arrival in your inbox or channel.');
    }
    public function rules(Request $request)
    {
        $this->authorizeTeam($request);
        $data=$request->validate(['min_severity'=>'required|in:Unknown,Low,Medium,High,Critical','mode'=>'required|in:immediate,daily_digest','digest_hour'=>'required|integer|min:0|max:23','timezone'=>'required|timezone']);
        DB::transaction(function () use ($data) {
            $rule=AlertRule::firstOrNew(); $rule->fill($data)->save();
            AuditLog::record($rule->team_id,'alert_rule.changed',$rule,$data);
        });
        return back()->with('message','Alert rule saved. KEV findings always send immediately.');
    }
    private function channelConfig(Request $request,string $type,array $previous=[]): array
    {
        if ($type!=='email') {
            $data=$request->validate(['webhook_url'=>($previous?'nullable':'required').'|string|max:4096']);
            $url=$data['webhook_url']??null;
            if (!$url && isset($previous['webhook_url'])) $url=$previous['webhook_url'];
            return ['webhook_url'=>WebhookDestination::validate($type,$url??'')];
        }
        $data=$request->validate(['recipient_ids'=>'nullable|array|max:100','recipient_ids.*'=>'integer|distinct']);
        $ids=array_map('intval',$data['recipient_ids']??[]);
        if ($ids && $request->user()->currentTeam->members()->whereIn('users.id',$ids)->count()!==count($ids)) {
            throw ValidationException::withMessages(['recipient_ids'=>'Choose members of this team only.']);
        }
        return ['recipient_ids'=>$ids];
    }
}
