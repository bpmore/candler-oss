<?php

namespace App\Actions;

use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class CloudJobAdmission
{
    private Closure $clock;

    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1_000_000_000;
    }

    /** @return array{url: string, host: string, scope: string, key: string, sleep: int, margin: int, maximum: int} */
    public function configuration(): array
    {
        $url = config('cloud-trial.cloud_url');
        $scope = config('cloud-trial.scope');
        $key = config('app.key');
        if (! config('cloud-trial.job_admission_enabled') || ! is_string($url)
            || ! preg_match('~\Ahttps://([a-z0-9]+(?:-[a-z0-9]+)*\.laravel\.cloud)\z~D', $url, $matches)
            || ! is_string($scope) || ! preg_match('/\A[a-zA-Z0-9:_-]{16,160}\z/D', $scope)
            || ! is_string($key)) {
            throw new RuntimeException('Cloud job admission is not configured.');
        }
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
        }
        $sleep = config('cloud-trial.sleep_seconds');
        $margin = config('cloud-trial.safety_seconds');
        $maximum = config('cloud-trial.maximum_job_seconds');
        if (! is_string($key) || strlen($key) < 32 || ! is_int($sleep) || $sleep < 60 || $sleep > 3600
            || ! is_int($margin) || $margin < 20 || ! is_int($maximum) || $maximum < 1 || $maximum >= $sleep - $margin) {
            throw new RuntimeException('Cloud job admission has an unsafe time budget.');
        }

        return ['url' => $url, 'host' => $matches[1], 'scope' => $scope,
            'key' => hash_hkdf('sha256', $key, 32, 'cloud-job-admission-v1', $url.'|'.$scope),
            'sleep' => $sleep, 'margin' => $margin, 'maximum' => $maximum];
    }

    /** @param array{scope: string, timestamp: int, nonce: string, job_seconds: int} $challenge */
    public function signature(array $challenge, string $direction): string
    {
        $settings = $this->configuration();
        if (! in_array($direction, ['request', 'response'], true)) {
            throw new RuntimeException('Invalid Cloud admission proof direction.');
        }

        return hash_hmac('sha256', implode('|', [$direction, $settings['host'], $challenge['scope'],
            $challenge['timestamp'], $challenge['nonce'], $challenge['job_seconds']]), $settings['key']);
    }

    public function secondsRemaining(float $deadline): float
    {
        return $deadline - ($this->clock)();
    }

    public function monotonicNow(): float
    {
        return ($this->clock)();
    }

    /**
     * The deadline starts BEFORE ingress, so connection, HTTP and queue-pop time
     * consume the budget. Call only for known ready work; never as an idle pulse.
     */
    public function deadline(int $jobSeconds, ?float $burstDeadline = null): float
    {
        $settings = $this->configuration();
        if ($jobSeconds < 1 || $jobSeconds > $settings['maximum']) {
            throw new RuntimeException('The job does not fit the Cloud awake window.');
        }
        if ($burstDeadline !== null && ! is_finite($burstDeadline)) {
            throw new RuntimeException('Invalid Cloud burst deadline.');
        }
        $started = ($this->clock)();
        $deadline = $started + $settings['sleep'] - $settings['margin'];
        if ($burstDeadline !== null) {
            $deadline = min($deadline, $burstDeadline);
        }
        if ($started + $jobSeconds >= $deadline) {
            throw new RuntimeException('Too little confirmed awake time remains for this job.');
        }
        $challenge = ['scope' => $settings['scope'], 'timestamp' => now()->timestamp,
            'nonce' => Str::random(32), 'job_seconds' => $jobSeconds];
        try {
            $response = Http::connectTimeout(3)->timeout(10)->withoutRedirecting()
                ->withOptions(['verify' => true])
                ->withUserAgent('Candler-Cloud-Job-Admission/1.0')
                ->withToken($this->signature($challenge, 'request'))
                ->acceptJson()->asJson()->post($settings['url'].'/api/cloud-job-admission', $challenge);
            $data = $response->json();
            if ($response->status() !== 200 || ! is_array($data) || ($data['challenge'] ?? null) !== $challenge
                || ! is_string($data['proof'] ?? null)
                || ! hash_equals($this->signature($challenge, 'response'), $data['proof'])) {
                throw new RuntimeException('Invalid Cloud admission response.');
            }
        } catch (Throwable) {
            throw new RuntimeException('Cloud did not confirm awake time.');
        }
        $finished = ($this->clock)();
        if ($finished < $started || $finished + $jobSeconds >= $deadline) {
            throw new RuntimeException('Too little confirmed awake time remains for this job.');
        }

        return $deadline;
    }
}
