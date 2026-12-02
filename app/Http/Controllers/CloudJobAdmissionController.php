<?php

namespace App\Http\Controllers;

use App\Actions\CloudJobAdmission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class CloudJobAdmissionController extends Controller
{
    public function __invoke(Request $request, CloudJobAdmission $admission): JsonResponse
    {
        try {
            $settings = $admission->configuration();
        } catch (RuntimeException) {
            abort(404);
        }
        abort_unless($request->getHost() === $settings['host'], 404);
        $challenge = $request->only(['scope', 'timestamp', 'nonce', 'job_seconds']);
        abort_unless(count($challenge) === 4 && $challenge['scope'] === $settings['scope']
            && is_int($challenge['timestamp']) && $challenge['timestamp'] <= now()->timestamp + 5
            && $challenge['timestamp'] >= now()->timestamp - 30
            && is_string($challenge['nonce']) && preg_match('/\A[a-zA-Z0-9]{32}\z/D', $challenge['nonce'])
            && is_int($challenge['job_seconds']) && $challenge['job_seconds'] > 0
            && $challenge['job_seconds'] <= $settings['maximum'], 401);
        $token = $request->bearerToken();
        abort_unless(is_string($token) && hash_equals($admission->signature($challenge, 'request'), $token), 401);
        $identity = hash('sha256', $settings['host'].'|'.$settings['scope']);
        abort_unless(Cache::add('cloud-job-admission:'.$identity.':'.$challenge['nonce'], true, 60), 409);

        return response()->json(['challenge' => $challenge, 'proof' => $admission->signature($challenge, 'response')])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
