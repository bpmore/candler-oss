<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWordfenceWebhook;
use App\Models\WordfenceWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WordfenceWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = config('candler.wordfence_webhook_secret');
        if (!is_string($secret) || strlen($secret) < 32) {
            return response()->json(['error' => 'Wordfence webhooks are not configured.'], 503);
        }
        $signature = $request->header('X-Wordfence-Signature');
        $body = $request->getContent();
        if (!is_string($signature) || !preg_match('/^[a-f0-9]{64}$/iD', $signature)
            || !hash_equals(hash_hmac('sha256', $body, $secret), strtolower($signature))) {
            Log::warning('Rejected Wordfence webhook signature.', ['ip' => $request->ip()]);

            return response()->json(['error' => 'Invalid signature.'], 401);
        }
        if (strlen($body) > 20 * 1024 * 1024) {
            return response()->json(['error' => 'Webhook payload is too large.'], 413);
        }
        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return response()->json(['error' => 'Invalid JSON payload.'], 400);
        }
        if (!is_array($payload) || !is_array($payload['vulnerabilities'] ?? null)) {
            return response()->json(['error' => 'Missing vulnerabilities object.'], 400);
        }
        $receipt = WordfenceWebhook::firstOrCreate(['payload_hash' => hash('sha256', $body)], [
            'payload' => $payload, 'status' => 'pending', 'received_at' => now(),
        ]);
        if (in_array($receipt->status, ['pending', 'failed'], true)) {
            $receipt->update(['status' => 'pending', 'error' => null]);
            ProcessWordfenceWebhook::dispatch($receipt->id);
        }

        return response()->json(['status' => $receipt->wasRecentlyCreated ? 'queued' : 'duplicate'], $receipt->wasRecentlyCreated ? 202 : 200);
    }
}
