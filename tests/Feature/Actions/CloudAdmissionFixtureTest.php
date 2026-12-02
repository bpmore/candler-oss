<?php

namespace Tests\Feature\Actions;

use App\Actions\CloudAdmissionFixture;
use App\Actions\CloudJobAdmission;
use Carbon\CarbonInterval;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class CloudAdmissionFixtureTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const URL = 'https://candler-production-fixture.laravel.cloud';

    private float $clock = 0.0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-admission-fixture.enabled' => true, 'cloud-trial.job_admission_enabled' => true,
            'cloud-trial.cloud_url' => self::URL, 'cloud-trial.scope' => 'candler:fixture:disposable-control',
            'cloud-trial.sleep_seconds' => 60, 'cloud-trial.safety_seconds' => 20,
            'cloud-trial.maximum_job_seconds' => 30, 'app.key' => 'base64:'.base64_encode(str_repeat('f', 32))]);
    }

    public function test_disabled_fixture_cannot_sleep_send_or_claim_a_run(): void
    {
        $fixture = $this->fixture();
        config(['cloud-admission-fixture.enabled' => false]);
        $states = [];

        $result = $fixture->run('extension', 'disabled-fixture-001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        });

        $this->assertSame(1, $result);
        $this->assertSame(['disabled'], array_column($states, 'phase'));
        Sleep::assertNeverSlept();
        Http::assertNothingSent();
        $this->assertDatabaseMissing('cache', ['key' => config('cache.prefix').'cloud-admission-fixture:v1:disabled-fixture-001']);
    }

    public function test_invalid_options_fail_without_network_or_waiting_and_sanitize_output(): void
    {
        $fixture = $this->fixture();
        foreach ([['invalid', 'valid-fixture-001', '90'], ['control', "secret\nnot-a-run-id", '90'],
            ['control', 'short', '90'], ['control', 'valid-fixture-001', '89'],
            ['extension', 'valid-fixture-001', '181'], ['control', 'valid-fixture-001', '99.5']] as [$mode, $id, $maximum]) {
            $states = [];

            $this->assertSame(1, $fixture->run($mode, $id, $maximum, function ($state) use (&$states): void {
                $states[] = $state;
            }));
            $this->assertSame('invalid_options', $states[0]['phase']);
            $this->assertStringNotContainsString('secret', json_encode($states));
        }
        Sleep::assertNeverSlept();
        Http::assertNothingSent();
    }

    public function test_unsafe_configuration_fails_before_claiming_or_waiting(): void
    {
        $fixture = $this->fixture();
        foreach (['cloud-trial.sleep_seconds' => 120, 'cloud-trial.maximum_job_seconds' => 24,
            'cloud-trial.cloud_url' => 'https://attacker.test', 'cloud-trial.job_admission_enabled' => false,
            'cache.stores.database.driver' => 'array'] as $key => $value) {
            $original = config($key);
            config([$key => $value]);
            $states = [];

            $this->assertSame(1, $fixture->run('control', 'configuration-test-001', '90', function ($state) use (&$states): void {
                $states[] = $state;
            }));
            $this->assertSame(['invalid_configuration'], array_column($states, 'phase'));
            config([$key => $original]);
        }
        Sleep::assertNeverSlept();
        Http::assertNothingSent();
    }

    public function test_control_waits_40_seconds_then_does_25_seconds_work_without_http(): void
    {
        $fixture = $this->fixture();
        $states = [];

        $result = $fixture->run('control', 'control-fixture-001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        });

        $this->assertSame(1, $result);
        $this->assertSame(['control_started', 'waiting', 'work_started', 'work_completed', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        $this->assertSame([0.0, 0.0, 40.0, 65.0, 65.0, 90.0], array_column($states, 'time'));
        Sleep::assertSleptTimes(90);
        Http::assertNothingSent();
    }

    public function test_extension_sends_once_at_40_seconds_and_never_during_idle(): void
    {
        $requestTimes = [];
        $fixture = $this->fixture(true, $requestTimes);
        $states = [];

        $result = $fixture->run('extension', 'extension-fixture-001', '180', function ($state) use (&$states): void {
            $states[] = $state;
        });

        $this->assertSame(1, $result);
        $this->assertSame([40.0], $requestTimes);
        $this->assertSame(['extension_started', 'waiting', 'admission_requested', 'admitted', 'work_started', 'work_completed', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        $this->assertSame([0.0, 0.0, 40.0, 40.0, 40.0, 65.0, 65.0, 180.0], array_column($states, 'time'));
        foreach ($states as $state) {
            $this->assertSame(['run_id', 'phase', 'time'], array_keys($state));
        }
        Sleep::assertSleptTimes(180);
        Http::assertSentCount(1);
    }

    public function test_a_new_process_instance_with_the_same_id_cannot_repeat_work_or_http(): void
    {
        $requestTimes = [];
        $fixture = $this->fixture(true, $requestTimes);
        $fixture->run('extension', 'restart-fixture-001', '90', function (): void {});
        $this->clock = 0.0;
        Cache::purge('database');
        $admission = new CloudJobAdmission(fn (): float => $this->clock);
        $restarted = new CloudAdmissionFixture($admission, fn (): float => $this->clock);
        $states = [];

        $restarted->run('extension', 'restart-fixture-001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        });

        $this->assertSame(['already_claimed', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        $this->assertSame([40.0], $requestTimes);
        Http::assertSentCount(1);
        Sleep::assertSleptTimes(180);
    }

    public function test_admission_failure_skips_work_and_keeps_idle_free_of_http_retries(): void
    {
        $fixture = $this->fixture();
        Http::fake([self::URL.'/api/cloud-job-admission' => Http::failedConnection()]);
        $states = [];

        $fixture->run('extension', 'failed-admission-001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        });

        $this->assertSame(['extension_started', 'waiting', 'admission_requested', 'admission_failed', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        Http::assertSentCount(1);
        Sleep::assertSleptTimes(90);
    }

    public function test_late_ingress_does_not_start_work_without_enough_awake_budget(): void
    {
        $fixture = $this->fixture();
        $admission = new CloudJobAdmission(fn (): float => $this->clock);
        Http::fake([self::URL.'/api/cloud-job-admission' => function (Request $request) use ($admission) {
            $this->clock += 16;

            return Http::response(['challenge' => $request->data(), 'proof' => $admission->signature($request->data(), 'response')]);
        }]);
        $states = [];

        $fixture->run('extension', 'slow-admission-001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        });

        $this->assertSame(['extension_started', 'waiting', 'admission_requested', 'admission_failed', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        Http::assertSentCount(1);
        Sleep::assertSleptTimes(74);
    }

    public function test_backward_clock_stops_without_starting_work(): void
    {
        $fixture = $this->fixture();
        Sleep::whenFakingSleep(function (): void {
            $this->clock = -1.0;
        });
        $states = [];

        $fixture->run('control', 'clock-failure-001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        });

        $this->assertSame(['control_started', 'waiting', 'clock_failed'], array_column($states, 'phase'));
        Http::assertNothingSent();
        Sleep::assertSleptTimes(1);
    }

    public function test_cache_failure_prevents_http_and_disposable_work(): void
    {
        $fixture = $this->fixture();
        config(['cache.stores.database.connection' => 'missing_fixture_connection']);
        $states = [];

        $fixture->run('extension', 'cache-failure-001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        });

        $this->assertSame(['cache_failed'], array_column($states, 'phase'));
        Sleep::assertNeverSlept();
        Http::assertNothingSent();
    }

    public function test_time_lost_after_admission_prevents_starting_disposable_work(): void
    {
        $requestTimes = [];
        $fixture = $this->fixture(true, $requestTimes);
        $states = [];

        $fixture->run('extension', 'lost-budget-0010', '90', function ($state) use (&$states): void {
            $states[] = $state;
            if ($state['phase'] === 'admitted') {
                $this->clock += 16;
            }
        });

        $this->assertSame(['extension_started', 'waiting', 'admission_requested', 'admitted', 'budget_exhausted', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        Http::assertSentCount(1);
        Sleep::assertSleptTimes(74);
    }

    public function test_time_lost_during_work_never_logs_work_completed(): void
    {
        $fixture = $this->fixture();
        Sleep::whenFakingSleep(function (): void {
            if ($this->clock === 41.0) {
                $this->clock = 91.0;
            }
        });
        $states = [];

        $fixture->run('control', 'interrupted-work-001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        });

        $this->assertSame(['control_started', 'waiting', 'work_started', 'work_interrupted', 'idle', 'idle_interrupted'], array_column($states, 'phase'));
        Http::assertNothingSent();
        Sleep::assertSleptTimes(41);
    }

    public function test_start_gate_expiry_never_claims_or_sends(): void
    {
        $fixture = $this->fixture();
        $states = [];
        $fixture->run('extension', 'gated-expiry-0001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        }, true);

        $this->assertSame(['waiting_for_start_gate', 'start_gate_expired'], array_column($states, 'phase'));
        $this->assertFalse(Cache::store('database')->has('cloud-admission-fixture:v1:gated-expiry-0001'));
        Http::assertNothingSent();
        Sleep::assertSleptTimes(90);
    }

    public function test_gate_releases_once_and_starts_work_clock_after_release(): void
    {
        $requestTimes = [];
        $fixture = $this->fixture(true, $requestTimes);
        $key = 'cloud-admission-fixture:v1:gated-release-0001';
        Sleep::whenFakingSleep(function (): void {
            if ($this->clock === 10.0) {
                Cache::store('database')->forever('cloud-admission-fixture:v1:gated-release-0001:ready', true);
            }
        });
        $states = [];
        $fixture->run('extension', 'gated-release-0001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        }, true);

        $this->assertSame([50.0], $requestTimes);
        $this->assertSame(['waiting_for_start_gate', 'extension_started', 'waiting', 'admission_requested', 'admitted', 'work_started', 'work_completed', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        $this->assertSame([0.0, 10.0, 10.0, 50.0, 50.0, 50.0, 75.0, 75.0, 90.0], array_column($states, 'time'));
        $this->assertTrue(Cache::store('database')->get($key));
        $this->assertFalse(Cache::store('database')->has($key.':ready'));
        Cache::store('database')->forever($key.':ready', true);
        $this->clock = 0.0;
        $states = [];
        $fixture->run('extension', 'gated-release-0001', '90', function ($state) use (&$states): void {
            $states[] = $state;
        }, true);
        $this->assertSame(['waiting_for_start_gate', 'already_claimed', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        Http::assertSentCount(1);
    }

    public function test_native_separation_requires_gate_and_full_safety_cap(): void
    {
        $fixture = $this->fixture();
        foreach ([[false, '180'], [true, '90']] as [$gate, $maximum]) {
            $states = [];
            $fixture->run('control', 'native-invalid-001', $maximum, function ($state) use (&$states): void {
                $states[] = $state;
            }, $gate, true);
            $this->assertSame(['invalid_options'], array_column($states, 'phase'));
        }
        Sleep::assertNeverSlept();
        Http::assertNothingSent();
    }

    public function test_native_control_does_110_seconds_without_http(): void
    {
        $fixture = $this->fixture();
        Cache::store('database')->forever('cloud-admission-fixture:v1:native-control-001:ready', true);
        $states = [];
        $fixture->run('control', 'native-control-001', '180', function ($state) use (&$states): void {
            $states[] = $state;
        }, true, true);
        $this->assertSame(['waiting_for_start_gate', 'control_started', 'waiting', 'work_started', 'work_completed', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        $this->assertSame([0.0, 0.0, 0.0, 0.0, 110.0, 110.0, 180.0], array_column($states, 'time'));
        Http::assertNothingSent();
    }

    public function test_native_extension_sends_once_at_55_then_finishes_at_80_seconds(): void
    {
        $requestTimes = [];
        $fixture = $this->fixture(true, $requestTimes);
        Cache::store('database')->forever('cloud-admission-fixture:v1:native-extension-001:ready', true);
        $states = [];
        $fixture->run('extension', 'native-extension-001', '180', function ($state) use (&$states): void {
            $states[] = $state;
        }, true, true);
        $this->assertSame([55.0], $requestTimes);
        $this->assertSame(['waiting_for_start_gate', 'extension_started', 'waiting', 'admission_requested', 'admitted', 'work_started', 'work_completed', 'idle', 'maximum_elapsed'], array_column($states, 'phase'));
        $this->assertSame([0.0, 0.0, 0.0, 55.0, 55.0, 55.0, 80.0, 80.0, 180.0], array_column($states, 'time'));
        Http::assertSentCount(1);
    }

    private function fixture(bool $fakeSuccess = false, array &$requestTimes = []): CloudAdmissionFixture
    {
        $this->freezeTime();
        Sleep::fake();
        Sleep::whenFakingSleep(function (CarbonInterval $duration): void {
            $this->clock += $duration->totalSeconds;
        });
        Http::preventStrayRequests();
        $admission = new CloudJobAdmission(fn (): float => $this->clock);
        if ($fakeSuccess) {
            Http::fake([self::URL.'/api/cloud-job-admission' => function (Request $request) use ($admission, &$requestTimes) {
                $requestTimes[] = $this->clock;

                return Http::response(['challenge' => $request->data(), 'proof' => $admission->signature($request->data(), 'response')]);
            }]);
        }

        return new CloudAdmissionFixture($admission, fn (): float => $this->clock);
    }
}
