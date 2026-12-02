<?php

namespace Tests\Feature;

use App\Jobs\ProbeCloudQueue;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class CloudQueueProbeTest extends TestCase
{
    private const APP = 'candler';

    private const RUN = 'candler-probe-disposable-20261101';

    private const NONCE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function fixture(bool $alarm = false, ?string $failAt = null): Repository
    {
        $this->freezeTime();
        config(['cloud-queue-probe.enabled' => true, 'cloud-queue-probe.app' => self::APP,
            'cloud-queue-probe.store' => 'probe-persistent', 'cache.stores.probe-persistent' => ['driver' => 'database']]);
        $cache = Cache::store('array');
        if ($failAt !== null) {
            $cache = new Repository(new class($failAt) extends ArrayStore
            {
                public function __construct(private string $failAt)
                {
                    parent::__construct();
                }

                public function put($key, $value, $seconds)
                {
                    return str_ends_with($key, ':'.$this->failAt) ? false : parent::put($key, $value, $seconds);
                }
            });
        }
        Cache::shouldReceive('store')->with('probe-persistent')->andReturn($cache);
        $cache->put(ProbeCloudQueue::keys(self::RUN)['permit'], ['nonce_sha256' => hash('sha256', self::NONCE),
            'sleep_seconds' => $alarm ? 3 : 1, 'timeout' => $alarm ? 1 : 10, 'alarm' => $alarm,
            'expires_at' => now()->addMinutes(10)->timestamp], 86400);

        return $cache;
    }

    private function rejected(ProbeCloudQueue $job): void
    {
        try {
            $job->handle();
            $this->fail('Unsafe probe ran.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Cloud queue probe', $error->getMessage());
        }
        $job->failed(new RuntimeException('PRIVATE_EXCEPTION'));
    }

    public function test_disabled_probe_cannot_claim_or_sleep(): void
    {
        $cache = $this->fixture();
        config(['cloud-queue-probe.enabled' => false]);
        Sleep::fake();
        $this->rejected(new ProbeCloudQueue(self::RUN, self::NONCE));
        $this->assertNull($cache->get(ProbeCloudQueue::keys(self::RUN)['claim']));
        Sleep::assertSleptTimes(0);
    }

    public function test_completion_is_once_only_and_replay_cannot_refresh_markers(): void
    {
        $cache = $this->fixture();
        Sleep::fake();
        $job = new ProbeCloudQueue(self::RUN, self::NONCE);
        $job->handle();
        $keys = ProbeCloudQueue::keys(self::RUN);
        $start = $cache->get($keys['started']);
        $done = $cache->get($keys['completed']);
        $this->assertSame(self::RUN, $start['run']);
        $this->assertSame(hash('sha256', self::NONCE), $done['nonce_sha256']);
        $this->assertSame(now()->timestamp, $done['at']);
        $this->assertStringNotContainsString(self::NONCE, json_encode($done));
        $this->travel(5)->seconds();
        (unserialize(serialize($job)))->handle();
        $job->failed(new RuntimeException('Private'));
        $this->assertSame($start, $cache->get($keys['started']));
        $this->assertSame($done, $cache->get($keys['completed']));
        $this->assertNull($cache->get($keys['failed']));
        Sleep::assertSlept(fn ($interval) => $interval->totalSeconds == 1);
        Sleep::assertSleptTimes(1);
    }

    public function test_wrong_tokens_and_cross_app_config_cannot_write(): void
    {
        $cache = $this->fixture();
        Sleep::fake();
        foreach ([str_repeat('b', 64), 'short'] as $nonce) {
            $this->rejected(new ProbeCloudQueue(self::RUN, $nonce));
        }
        config(['cloud-queue-probe.app' => 'another-app']);
        $this->rejected(new ProbeCloudQueue(self::RUN, self::NONCE));
        $this->assertNull($cache->get(ProbeCloudQueue::keys(self::RUN)['claim']));
        $this->assertNull($cache->get(ProbeCloudQueue::keys(self::RUN)['failed']));
        Sleep::assertSleptTimes(0);
    }

    public function test_malformed_runs_options_and_nonpersistent_cache_cannot_write(): void
    {
        $cache = $this->fixture();
        Sleep::fake();
        $invalid = [new ProbeCloudQueue('../outside', self::NONCE), new ProbeCloudQueue(self::RUN, self::NONCE, 0),
            new ProbeCloudQueue(self::RUN, self::NONCE, 4), new ProbeCloudQueue(self::RUN, self::NONCE, 1, true)];
        $job = new ProbeCloudQueue(self::RUN, self::NONCE);
        $job->timeout = 11;
        $invalid[] = $job;
        foreach (['tries' => 2, 'failOnTimeout' => false, 'queue' => 'default'] as $field => $value) {
            $job = new ProbeCloudQueue(self::RUN, self::NONCE);
            $job->{$field} = $value;
            $invalid[] = $job;
        }
        foreach ($invalid as $job) {
            $this->rejected($job);
        }
        config(['cache.stores.probe-persistent.driver' => 'array']);
        $this->rejected(new ProbeCloudQueue(self::RUN, self::NONCE));
        $this->assertNull($cache->get(ProbeCloudQueue::keys(self::RUN)['claim']));
        Sleep::assertSleptTimes(0);
    }

    public function test_expired_or_mismatched_permission_cannot_claim(): void
    {
        $cache = $this->fixture();
        Sleep::fake();
        $keys = ProbeCloudQueue::keys(self::RUN);
        $permit = $cache->get($keys['permit']);
        foreach ([['expires_at' => now()->timestamp], ['expires_at' => now()->addHours(2)->timestamp],
            ['sleep_seconds' => 3], ['timeout' => 1], ['alarm' => true], ['extra' => 'unknown']] as $change) {
            $cache->put($keys['permit'], array_replace($permit, $change), 86400);
            $this->rejected(new ProbeCloudQueue(self::RUN, self::NONCE));
            $this->assertNull($cache->get($keys['claim']));
        }
        Sleep::assertSleptTimes(0);
    }

    public function test_atomic_claim_already_owned_prevents_any_synthetic_work(): void
    {
        $cache = $this->fixture();
        Sleep::fake();
        $keys = ProbeCloudQueue::keys(self::RUN);
        $cache->add($keys['claim'], ['owned' => 'other-attempt'], 86400);
        (new ProbeCloudQueue(self::RUN, self::NONCE))->handle();
        $this->assertSame(['owned' => 'other-attempt'], $cache->get($keys['claim']));
        $this->assertNull($cache->get($keys['started']));
        $this->assertNull($cache->get($keys['completed']));
        Sleep::assertSleptTimes(0);
    }

    public function test_fresh_failed_instance_marks_only_its_owned_alarm_probe(): void
    {
        $cache = $this->fixture(true);
        Sleep::fake();
        $keys = ProbeCloudQueue::keys(self::RUN);
        $job = new ProbeCloudQueue(self::RUN, self::NONCE, 3, true);
        $job->failed(new RuntimeException('No claim yet'));
        $this->assertNull($cache->get($keys['failed']));
        Sleep::whenFakingSleep(function () use ($cache, $keys): void {
            $this->assertNotNull($cache->get($keys['started']));
            $this->assertNull($cache->get($keys['completed']));
            throw new TimeoutExceededException('PRIVATE_EXCEPTION');
        });
        try {
            $job->handle();
            $this->fail('Synthetic interruption was ignored.');
        } catch (TimeoutExceededException $exception) {
            (unserialize(serialize($job)))->failed($exception);
        }
        $failed = $cache->get($keys['failed']);
        $this->travel(5)->seconds();
        (unserialize(serialize($job)))->failed(new TimeoutExceededException('Private repeat'));
        $this->assertSame($failed, $cache->get($keys['failed']));
        $this->assertSame('timeout', $failed['reason']);
        $this->assertSame(self::RUN, $failed['run']);
        $this->assertStringNotContainsString('PRIVATE_EXCEPTION', json_encode($failed));
        $this->assertNull($cache->get($keys['completed']));
        (new ProbeCloudQueue(self::RUN, str_repeat('b', 64), 3, true))->failed(new RuntimeException('Private'));
        $this->assertSame($failed, $cache->get($keys['failed']));
        $job->handle();
        Sleep::assertSlept(fn ($interval) => $interval->totalSeconds == 3);
        Sleep::assertSleptTimes(1);
    }

    public function test_generic_interruption_records_fixed_failure_without_exception_details(): void
    {
        $cache = $this->fixture();
        Sleep::fake();
        $keys = ProbeCloudQueue::keys(self::RUN);
        $job = new ProbeCloudQueue(self::RUN, self::NONCE);
        Sleep::whenFakingSleep(fn () => throw new RuntimeException('PRIVATE_EXCEPTION'));
        try {
            $job->handle();
            $this->fail('Synthetic interruption was ignored.');
        } catch (RuntimeException $exception) {
            (unserialize(serialize($job)))->failed($exception);
        }
        $this->assertSame('failed', $cache->get($keys['failed'])['reason']);
        $this->assertStringNotContainsString('PRIVATE_EXCEPTION', json_encode($cache->get($keys['failed'])));
        $this->assertNull($cache->get($keys['completed']));
        Sleep::assertSleptTimes(1);
    }

    public function test_failed_start_checkpoint_keeps_claim_without_doing_work(): void
    {
        $cache = $this->fixture(false, 'started');
        Sleep::fake();
        $this->rejected(new ProbeCloudQueue(self::RUN, self::NONCE));
        $keys = ProbeCloudQueue::keys(self::RUN);
        $this->assertNotNull($cache->get($keys['claim']));
        $this->assertNull($cache->get($keys['started']));
        $this->assertNull($cache->get($keys['completed']));
        (new ProbeCloudQueue(self::RUN, self::NONCE))->handle();
        Sleep::assertSleptTimes(0);
    }

    public function test_failed_completion_checkpoint_cannot_repeat_work(): void
    {
        $cache = $this->fixture(false, 'completed');
        Sleep::fake();
        $this->rejected(new ProbeCloudQueue(self::RUN, self::NONCE));
        $keys = ProbeCloudQueue::keys(self::RUN);
        $this->assertNotNull($cache->get($keys['claim']));
        $this->assertNotNull($cache->get($keys['started']));
        $this->assertNull($cache->get($keys['completed']));
        $this->assertSame('failed', $cache->get($keys['failed'])['reason']);
        (new ProbeCloudQueue(self::RUN, self::NONCE))->handle();
        Sleep::assertSleptTimes(1);
    }
}
