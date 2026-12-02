<?php

namespace App\Actions;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Throwable;

/** Disposable lifecycle work only. Never call from an application worker. */
class CloudAdmissionFixture
{
    private Closure $clock;

    public function __construct(private CloudJobAdmission $admission, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1_000_000_000;
    }

    /** @param Closure(array{run_id: string, phase: string, time: float}): void $emit */
    public function run(string $mode, string $runId, string $maximum, Closure $emit, bool $startGate = false, bool $nativeSeparation = false): int
    {
        $started = ($this->clock)();
        $validId = preg_match('/\A[a-z0-9][a-z0-9-]{15,63}\z/D', $runId) === 1;
        $log = function (string $phase) use ($emit, $runId, $validId, $started): void {
            $emit(['run_id' => $validId ? $runId : 'invalid', 'phase' => $phase,
                'time' => round(max(0, ($this->clock)() - $started), 3)]);
        };
        if (! $validId || ! in_array($mode, ['control', 'extension'], true)
            || ! preg_match('/\A(?:9[0-9]|1[0-7][0-9]|180)\z/D', $maximum)
            || ($nativeSeparation && (! $startGate || $maximum !== '180'))) {
            $log('invalid_options');

            return 1;
        }
        if (! config('cloud-admission-fixture.enabled')) {
            $log('disabled');

            return 1;
        }
        try {
            $settings = $this->admission->configuration();
            if ($settings['sleep'] !== 60 || $settings['maximum'] < 25
                || config('cache.stores.database.driver') !== 'database') {
                $log('invalid_configuration');

                return 1;
            }
        } catch (Throwable) {
            $log('invalid_configuration');

            return 1;
        }
        $until = $started + (int) $maximum;
        try {
            $cache = Cache::store('database');
            $key = 'cloud-admission-fixture:v1:'.$runId;
            if ($startGate) {
                $log('waiting_for_start_gate');
            }
            $claimed = null;
            for ($turn = 0; $turn < 181; $turn++) {
                if (($this->clock)() >= $until) {
                    $log('start_gate_expired');

                    return 1;
                }
                // Only an operator-created disposable token can release a gated run.
                // The same lock fences both token consumption and the permanent marker.
                $claimed = $cache->lock($key.':claim', 10)->get(function () use ($cache, $key, $startGate): ?bool {
                    if ($cache->has($key)) {
                        return false;
                    }
                    if ($startGate && $cache->get($key.':ready') !== true) {
                        return null;
                    }
                    if (! $cache->forever($key, true)) {
                        throw new \RuntimeException('Fixture claim failed.');
                    }
                    if ($startGate) {
                        $cache->forget($key.':ready');
                    }

                    return true;
                });
                if ($claimed !== null || ! $startGate) {
                    break;
                }
                $current = ($this->clock)();
                if (! $this->waitUntil(min($until, $current + 1), $until)) {
                    $log('clock_failed');

                    return 1;
                }
            }
        } catch (Throwable) {
            $log('cache_failed');

            return 1;
        }
        if ($claimed !== true) {
            $log('already_claimed');

            return $this->idle($until, $log);
        }
        $workStarted = ($this->clock)();
        $waitSeconds = $nativeSeparation ? ($mode === 'control' ? 0 : 55) : 40;
        $workSeconds = $nativeSeparation && $mode === 'control' ? 110 : 25;
        $log($mode.'_started');
        $log('waiting');
        if (! $this->waitUntil($workStarted + $waitSeconds, $until)) {
            $log('clock_failed');

            return 1;
        }
        $deadline = $until;
        if ($mode === 'extension') {
            $log('admission_requested');
            try {
                $deadline = min($until, $this->admission->deadline(25));
            } catch (Throwable) {
                $log('admission_failed');

                return $this->idle($until, $log);
            }
            $log('admitted');
        }
        $workUntil = ($this->clock)() + $workSeconds;
        if ($workUntil >= $deadline) {
            $log('budget_exhausted');

            return $this->idle($until, $log);
        }
        $log('work_started');
        if (! $this->waitUntil($workUntil, min($deadline, $until))) {
            $log('work_interrupted');

            return $this->idle($until, $log);
        }
        $log('work_completed');

        return $this->idle($until, $log);
    }

    /** @param Closure(string): void $log */
    private function idle(float $until, Closure $log): int
    {
        $log('idle');
        if (! $this->waitUntil($until, $until)) {
            $log('idle_interrupted');

            return 1;
        }
        $log('maximum_elapsed');

        // Reaching the cap is not evidence of native sleep. Stop this disposable run.
        return 1;
    }

    private function waitUntil(float $target, float $maximum): bool
    {
        $last = ($this->clock)();
        for ($turn = 0; $turn < 181; $turn++) {
            $current = ($this->clock)();
            if (! is_finite($current) || $current < $last || $current > $maximum) {
                return false;
            }
            if ($current >= $target) {
                return true;
            }
            Sleep::for(min(1.0, $target - $current, $maximum - $current))->seconds();
            $last = $current;
        }

        return false;
    }
}
