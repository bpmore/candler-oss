<?php
namespace App\Http\Controllers\GitHub;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessGitHubWebhook;
use App\Models\GitHubWebhook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    public function __invoke(Request $request)
    {
        $secret=config('candler.github.webhook_secret');
        if (!is_string($secret) || strlen($secret)<32) return response()->json(['error'=>'GitHub webhooks are not configured.'],503);
        $body=$request->getContent(); $signature=$request->header('X-Hub-Signature-256');
        if (!is_string($signature) || !preg_match('/^sha256=[a-f0-9]{64}$/D',$signature)
            || !hash_equals('sha256='.hash_hmac('sha256',$body,$secret),$signature)) {
            Log::warning('Rejected GitHub webhook signature.');
            return response()->json(['error'=>'Invalid signature.'],401);
        }
        if (strlen($body)>20*1024*1024) return response()->json(['error'=>'Payload exceeds 20 MB.'],413);
        $delivery=$request->header('X-GitHub-Delivery'); $event=$request->header('X-GitHub-Event');
        if (!is_string($delivery) || !preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$delivery)) return response()->json(['error'=>'Missing delivery ID.'],400);
        if (!in_array($event,['push','installation','installation_repositories'],true)) return response()->json(['status'=>'ignored']);
        try { $payload=json_decode($body,true,128,JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return response()->json(['error'=>'Invalid JSON.'],400); }
        if (!is_array($payload) || !is_int($payload['installation']['id']??null)) return response()->json(['error'=>'Missing installation identity.'],400);
        // Database defaults are not hydrated into a newly created Eloquent model.
        // Set pending explicitly so the first delivery is actually dispatched.
        $receipt=GitHubWebhook::firstOrCreate(['delivery_id'=>$delivery],['event'=>$event,'payload_hash'=>hash('sha256',$body),'payload'=>$payload,'status'=>'pending','received_at'=>now()]);
        if ($receipt->payload_hash!==hash('sha256',$body) || $receipt->event!==$event) return response()->json(['error'=>'Delivery ID was already used for different data.'],409);
        if ($receipt->status==='pending') ProcessGitHubWebhook::dispatch($receipt->id);
        return response()->json(['status'=>$receipt->wasRecentlyCreated?'queued':'duplicate'],$receipt->wasRecentlyCreated?202:200);
    }
}
