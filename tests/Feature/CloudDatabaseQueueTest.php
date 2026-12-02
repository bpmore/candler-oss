<?php

namespace Tests\Feature;

use App\Actions\CloudJobAdmission;
use App\Console\CloudDatabaseQueue;
use App\Console\CloudQueueRuntime;
use App\Jobs\RecoverAlerts;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CloudDatabaseQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A new independent in-memory database has no wrapping RefreshDatabase transaction.
        config(['database.connections.queue-isolated' => array_merge(config('database.connections.sqlite'),
            ['database' => ':memory:', 'url' => null]), 'database.default' => 'queue-isolated']);
        foreach (['0001_01_01_000001_create_cache_table.php', '0001_01_01_000002_create_jobs_table.php',
            '2026_11_01_041930_create_cloud_queue_safety_tables.php',
            '2026_11_01_051019_add_burst_credits_to_cloud_queue_admission_states.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    protected function tearDown(): void
    {
        DB::purge('queue-isolated');
        parent::tearDown();
    }

    private float $clock = 100;

    private const URL = 'https://candler-production-test.laravel.cloud';

    private function queue(int $retryAfter = 90): CloudDatabaseQueue
    {
        $this->freezeTime();
        config(['cloud-trial.job_admission_enabled' => true, 'cloud-trial.cloud_url' => self::URL,
            'cloud-trial.scope' => 'candler:test-environment:reviewed-deployment',
            'cloud-trial.sleep_seconds' => 60, 'cloud-trial.safety_seconds' => 20,
            'cloud-trial.maximum_job_seconds' => 30, 'cloud-trial.queue_database' => ':memory:',
            'cloud-trial.null_timeout_jobs' => [],
            'cloud-trial.queues' => ['trial'], 'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'queue.connections.cloud-trial-test' => ['driver' => 'cloud-database', 'connection' => 'queue-isolated',
                'table' => 'jobs', 'queue' => 'trial', 'retry_after' => $retryAfter, 'after_commit' => false]]);
        $this->app->instance(CloudJobAdmission::class, new CloudJobAdmission(fn (): float => $this->clock));
        Http::preventStrayRequests();

        Event::dispatch(new WorkerStarting('cloud-trial-test', 'trial', new WorkerOptions(maxTries: 3)));

        return $this->app['queue']->connection('cloud-trial-test');
    }

    private function acceptAdmission(): void
    {
        Http::fake([self::URL.'/api/cloud-job-admission' => function (Request $request) {
            $challenge = $request->data();
            $this->clock += 1;

            return Http::response(['challenge' => $challenge,
                'proof' => $this->app->make(CloudJobAdmission::class)->signature($challenge, 'response')]);
        }]);
    }

    public function test_empty_delayed_or_already_reserved_work_never_pulses_ingress(): void
    {
        $this->freezeTime();
        $queue = $this->queue();
        Http::fake();
        $this->assertNull($queue->pop('trial'));
        $queue->later(100, new CloudAdmissionQueueFixture, '', 'trial');
        $id = $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        DB::table('jobs')->where('id', $id)->update(['reserved_at' => now()->timestamp]);
        $this->assertNull($queue->pop('trial'));
        $this->assertSame(2, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('cloud_queue_admission_states')->first()->burst_count);
        Http::assertNothingSent();
    }

    public function test_failed_proof_preserves_the_exact_row_and_stops_repeated_ingress(): void
    {
        $this->freezeTime();
        $queue = $this->queue();
        Http::fake([self::URL.'/api/cloud-job-admission' => Http::failedConnection()]);
        $id = $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        $before = (array) DB::table('jobs')->find($id);

        $this->assertNull($queue->pop('trial'));
        $this->assertNull($queue->pop('trial'));
        $this->assertSame($before, (array) DB::table('jobs')->find($id));
        Http::assertSentCount(1);
        foreach ([2, 3] as $failures) {
            $this->travel(151)->seconds();
            $this->assertNull($queue->pop('trial'));
            $this->assertSame($failures, DB::table('cloud_queue_admission_states')->first()->failures);
        }
        $this->travel(3600)->seconds();
        $this->assertNull($queue->pop('trial'));
        $this->assertNotNull(DB::table('cloud_queue_admission_states')->first()->halted_at);
        Http::assertSentCount(3);
        $queue->resetCircuit();
        $this->assertSame(0, DB::table('cloud_queue_admission_states')->first()->failures);
        $this->assertNull(DB::table('cloud_queue_admission_states')->first()->halted_at);
    }

    public function test_daemon_worker_executes_one_confirmed_job_and_acknowledges_it(): void
    {
        CloudAdmissionQueueFixture::$handled = 0;
        $queue = $this->queue();
        $this->acceptAdmission();
        $queue->push(new CloudAdmissionQueueFixture, '', 'trial');

        $this->artisan('queue:work', ['connection' => 'cloud-trial-test', '--queue' => 'trial',
            '--max-jobs' => 1, '--timeout' => 20, '--memory' => 256])->assertSuccessful();

        $this->assertSame(1, CloudAdmissionQueueFixture::$handled);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount(1);
    }

    public function test_oversized_item_is_held_byte_exactly_and_healthy_work_can_pass(): void
    {
        $queue = $this->queue();
        $this->acceptAdmission();
        $id = $queue->push(new CloudAdmissionQueueFixture(31), '', 'trial');
        $before = DB::table('jobs')->find($id);
        $healthy = $queue->push(new CloudAdmissionQueueFixture(20), '', 'trial');

        $job = $queue->pop('trial');

        $this->assertSame($healthy, $job->getJobId());
        $held = DB::table('cloud_queue_holds')->first();
        $this->assertSame($before->payload, $held->payload);
        $this->assertSame($before->attempts, $held->attempts);
        $this->assertSame($id, $held->source_id);
        $this->assertSame('outside_budget', $held->reason);
        Http::assertSentCount(1);
        $this->expectException(RuntimeException::class);
        $queue->restore($held->id);
    }

    public function test_unknown_queue_and_short_reservation_are_refused_without_ingress(): void
    {
        $queue = $this->queue(60);
        Http::fake();
        foreach (['trial', 'unowned'] as $name) {
            try {
                $queue->pop($name);
                $this->fail('Unsafe queue configuration must not run.');
            } catch (RuntimeException $error) {
                $this->assertSame('Cloud queue database, table or reservation scope is unsafe.', $error->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_an_expired_reservation_is_recovered_once_after_a_fresh_proof(): void
    {
        $this->freezeTime();
        $queue = $this->queue();
        $this->acceptAdmission();
        $id = $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        DB::table('jobs')->where('id', $id)->update(['reserved_at' => now()->subSeconds(91)->timestamp, 'attempts' => 1]);
        $job = $queue->pop('trial');
        $this->assertSame($id, $job->getJobId());
        $this->assertSame(2, $job->attempts());
        $this->assertNull($queue->pop('trial'));
        Http::assertSentCount(1);
    }

    public function test_queue_reservation_and_startup_delays_cannot_extend_the_deadline(): void
    {
        CloudAdmissionQueueFixture::$handled = 0;
        $queue = $this->queue();
        $this->acceptAdmission();
        $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        $job = $queue->pop('trial');
        $this->assertSame(20, $job->timeout());
        $this->clock = 135;
        $this->assertSame(5, $job->timeout());
        $job->fire();
        $this->assertTrue($job->isReleased());
        $this->assertSame(0, DB::table('jobs')->first()->attempts);
        $this->assertNull(DB::table('jobs')->first()->reserved_at);
        $this->assertSame(0, CloudAdmissionQueueFixture::$handled);
    }

    public function test_null_timeout_requires_explicit_review_and_holds_without_business_failure(): void
    {
        $queue = $this->queue();
        Http::fake();
        $id = $queue->push(new RecoverAlerts, '', 'trial');
        $payload = DB::table('jobs')->find($id)->payload;

        $this->assertNull($queue->pop('trial'));
        $held = DB::table('cloud_queue_holds')->first();
        $this->assertSame('unreviewed_timeout', $held->reason);
        $this->assertSame($payload, $held->payload);
        $this->assertSame(0, $held->attempts);
        $this->assertDatabaseCount('failed_jobs', 0);
        Http::assertNothingSent();

        config(['cloud-trial.null_timeout_jobs' => [RecoverAlerts::class => 20]]);
        $this->artisan('candler:cloud-queue-recover', ['connection' => 'cloud-trial-test', '--restore' => (string) $held->id, '--confirm' => true])->assertSuccessful();
        $this->assertSame($payload, DB::table('jobs')->first()->payload);
        $this->assertNotNull(DB::table('cloud_queue_holds')->first()->restored_at);
    }

    public function test_malformed_payload_is_held_without_blocking_an_encrypted_job(): void
    {
        $queue = $this->queue();
        $this->acceptAdmission();
        $queue->pushRaw('{broken', 'trial');
        $id = $queue->push(new CloudEncryptedAdmissionFixture, '', 'trial');
        $before = DB::table('jobs')->find($id)->payload;

        $job = $queue->pop('trial');

        $this->assertSame($id, $job->getJobId());
        $this->assertSame($before, $job->getRawBody());
        $this->assertSame('{broken', DB::table('cloud_queue_holds')->first()->payload);
        $this->assertSame('invalid_payload', DB::table('cloud_queue_holds')->first()->reason);
        $this->assertSame(0, DB::table('jobs')->first()->attempts);
        Http::assertSentCount(1);
    }

    public function test_late_start_is_attempt_neutral_and_cannot_trigger_failed_callback(): void
    {
        CloudOneAttemptFixture::$failed = 0;
        $queue = $this->queue();
        $this->acceptAdmission();
        $queue->push(new CloudOneAttemptFixture, '', 'trial');
        $job = $queue->pop('trial');
        $this->clock = 135;

        $this->app['queue.worker']->process('cloud-trial-test', $job, new WorkerOptions(maxTries: 1));

        $this->assertTrue($job->isReleased());
        $this->assertSame(0, CloudOneAttemptFixture::$failed);
        $this->assertSame(0, DB::table('jobs')->first()->attempts);
        $this->assertNull(DB::table('jobs')->first()->reserved_at);
        $this->assertDatabaseCount('failed_jobs', 0);
        Http::assertSentCount(1);
    }

    public function test_unstarted_expired_reservation_does_not_consume_an_attempt(): void
    {
        $this->freezeTime();
        $queue = $this->queue();
        $this->acceptAdmission();
        $id = $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        $queue->pop('trial');
        $this->assertSame(0, DB::table('jobs')->find($id)->attempts);
        $this->travel(151)->seconds();

        $job = $queue->pop('trial');

        $this->assertSame(1, $job->attempts());
        $this->assertSame(0, DB::table('jobs')->find($id)->attempts);
        Http::assertSentCount(2);
    }

    public function test_scope_mismatch_and_once_mode_are_refused_before_ingress(): void
    {
        $queue = $this->queue();
        Http::fake();
        config(['cloud-trial.queue_database' => 'another_database']);
        try {
            $queue->pop('trial');
            $this->fail('Database pin must be enforced.');
        } catch (RuntimeException $error) {
            $this->assertSame('Cloud queue database, table or reservation scope is unsafe.', $error->getMessage());
        }
        config(['cloud-trial.queue_database' => ':memory:']);
        try {
            $input = new ArrayInput(['connection' => 'cloud-trial-test', '--once' => true],
                new InputDefinition([
                    new InputArgument('connection'),
                    new InputOption('once', null, InputOption::VALUE_NONE),
                ]));
            Event::dispatch(new CommandStarting('queue:work', $input, new NullOutput));
            $this->fail('Once mode must not bypass alarms.');
        } catch (RuntimeException $error) {
            $this->assertSame('Cloud safe queues refuse --once; use the daemon worker.', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_unenforced_signals_and_non_daemon_pop_are_refused(): void
    {
        $queue = $this->queue();
        Http::fake();
        Worker::$killOnTimeout = false;
        try {
            $queue->pop('trial');
            $this->fail('Disabled hard timeouts must not run.');
        } catch (RuntimeException $error) {
            $this->assertSame('Cloud safe queues require the daemon worker and enforced pcntl timeouts.', $error->getMessage());
        } finally {
            Worker::$killOnTimeout = true;
        }
        $this->app->instance(CloudQueueRuntime::class, new CloudQueueRuntime);
        config(['queue.connections.other-trial-test' => config('queue.connections.cloud-trial-test')]);
        try {
            $this->app['queue']->connection('other-trial-test')->pop('trial');
            $this->fail('Pop outside a daemon must not run.');
        } catch (RuntimeException $error) {
            $this->assertSame('Cloud safe queues refuse --once and non-daemon execution.', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_recovery_refuses_cross_scope_duplicate_and_unconfirmed_restores(): void
    {
        $queue = $this->queue();
        Http::fake();
        $queue->push(new CloudAdmissionQueueFixture(31), '', 'trial');
        $queue->pop('trial');
        $id = DB::table('cloud_queue_holds')->first()->id;
        config(['cloud-trial.maximum_job_seconds' => 32]);

        $this->artisan('candler:cloud-queue-recover', ['connection' => 'cloud-trial-test', '--restore' => (string) $id])->assertFailed();
        $this->assertDatabaseCount('jobs', 0);
        $original = config('cloud-trial.scope');
        config(['cloud-trial.scope' => 'another:reviewed:app-environment']);
        $this->artisan('candler:cloud-queue-recover', ['connection' => 'cloud-trial-test', '--restore' => (string) $id, '--confirm' => true])->assertFailed();
        config(['cloud-trial.scope' => $original]);
        $queue->restore($id);
        $this->assertDatabaseCount('jobs', 1);
        $this->expectException(RuntimeException::class);
        $queue->restore($id);
    }

    public function test_expired_and_exhausted_rows_are_held_without_ingress_or_failed_callbacks(): void
    {
        CloudOneAttemptFixture::$failed = 0;
        $queue = $this->queue();
        Http::fake();
        $id = $queue->push(new CloudOneAttemptFixture, '', 'trial');
        DB::table('jobs')->where('id', $id)->update(['attempts' => 1]);
        $id = $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        $payload = json_decode(DB::table('jobs')->find($id)->payload, true);
        $payload['retryUntil'] = now()->subSecond()->timestamp;
        DB::table('jobs')->where('id', $id)->update(['payload' => json_encode($payload)]);

        $this->assertNull($queue->pop('trial'));

        $this->assertSame(['attempts_exhausted', 'expired_retry_deadline'], DB::table('cloud_queue_holds')->orderBy('id')->pluck('reason')->all());
        $this->assertSame(0, CloudOneAttemptFixture::$failed);
        $this->assertDatabaseCount('failed_jobs', 0);
        Http::assertNothingSent();
    }

    public function test_recovery_listing_displays_only_metadata_and_confirmed_reset_preserves_work(): void
    {
        $queue = $this->queue();
        Http::fake();
        $queue->pushRaw('PRIVATE_PAYLOAD_MUST_NOT_BE_DISPLAYED', 'trial');
        $queue->pop('trial');
        DB::table('cloud_queue_admission_states')->update(['failures' => 3, 'halted_at' => now()->timestamp]);

        $this->artisan('candler:cloud-queue-recover', ['connection' => 'cloud-trial-test'])
            ->expectsOutputToContain('invalid_payload')->doesntExpectOutputToContain('PRIVATE_PAYLOAD_MUST_NOT_BE_DISPLAYED')->assertSuccessful();
        $this->artisan('candler:cloud-queue-recover', ['connection' => 'cloud-trial-test', '--reset-circuit' => true])->assertFailed();
        $this->assertSame(3, DB::table('cloud_queue_admission_states')->first()->failures);
        $this->artisan('candler:cloud-queue-recover', ['connection' => 'cloud-trial-test', '--reset-circuit' => true, '--confirm' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('cloud_queue_admission_states')->first()->failures);
        $this->assertSame('PRIVATE_PAYLOAD_MUST_NOT_BE_DISPLAYED', DB::table('cloud_queue_holds')->first()->payload);
        Http::assertNothingSent();
    }

    public function test_five_credits_are_shared_across_connections_and_queues_then_idle_cannot_extend_block(): void
    {
        config(['cloud-trial.maximum_burst_jobs' => 5]);
        $queue = $this->queue();
        config(['cloud-trial.queues' => ['trial', 'other'],
            'queue.connections.second-trial' => config('queue.connections.cloud-trial-test')]);
        Event::dispatch(new WorkerStarting('second-trial', 'other', new WorkerOptions(maxTries: 3)));
        $second = $this->app['queue']->connection('second-trial');
        $this->acceptAdmission();
        for ($i = 0; $i < 6; $i++) {
            $queue->push(new CloudAdmissionQueueFixture, '', $i % 2 === 0 ? 'trial' : 'other');
        }
        $start = now()->timestamp;
        for ($i = 0; $i < 5; $i++) {
            $job = $i % 2 === 0 ? $queue->pop('trial') : $second->pop('other');
            $this->assertNotNull($job);
            $job->delete();
        }
        $state = DB::table('cloud_queue_admission_states')->first();
        $this->assertSame(5, $state->burst_count);
        $this->assertSame($start + 150, $state->burst_resume_after);
        for ($i = 0; $i < 3; $i++) {
            $this->assertNull($second->pop('other'));
        }
        $this->assertSame($state->burst_resume_after, DB::table('cloud_queue_admission_states')->first()->burst_resume_after);
        $queue->resetCircuit();
        $this->assertNull($second->pop('other'));
        Http::assertSentCount(5);
        $this->travel(149)->seconds();
        $this->assertNull($second->pop('other'));
        $this->travel(1)->seconds();
        $this->assertNotNull($second->pop('other'));
        $this->assertSame(1, DB::table('cloud_queue_admission_states')->first()->burst_count);
        Http::assertSentCount(6);
    }

    public function test_later_jobs_cannot_slide_the_work_window_or_renew_it_before_quiet_sleep(): void
    {
        $queue = $this->queue();
        $this->acceptAdmission();
        for ($i = 0; $i < 3; $i++) {
            $queue->push(new CloudAdmissionQueueFixture(5), '', 'trial');
        }
        $start = now()->timestamp;
        $queue->pop('trial')->delete();
        $this->travel(20)->seconds();
        $this->clock += 20;
        $queue->pop('trial')->delete();
        $before = (array) DB::table('jobs')->first();
        $this->travel(14)->seconds();
        $this->clock += 14;

        $this->assertNull($queue->pop('trial'));
        $this->assertSame($before, (array) DB::table('jobs')->first());
        $this->assertSame($start + 150, DB::table('cloud_queue_admission_states')->first()->burst_resume_after);
        $this->assertSame(0, DB::table('cloud_queue_admission_states')->first()->failures);
        Http::assertSentCount(2);

        $this->travel(66)->seconds();
        $this->clock += 66;
        $this->assertNull($queue->pop('trial'));
        Http::assertSentCount(2);

        $this->travel(50)->seconds();
        $this->clock += 50;
        $this->assertNotNull($queue->pop('trial'));
        $this->assertSame(1, DB::table('cloud_queue_admission_states')->first()->burst_count);
        Http::assertSentCount(3);
    }

    public function test_a_backward_wall_clock_does_not_send_ingress_or_reserve_work(): void
    {
        $queue = $this->queue();
        $this->acceptAdmission();
        $queue->push(new CloudAdmissionQueueFixture(5), '', 'trial');
        $queue->push(new CloudAdmissionQueueFixture(5), '', 'trial');
        $queue->pop('trial')->delete();
        $before = (array) DB::table('jobs')->first();
        $state = (array) DB::table('cloud_queue_admission_states')->first();
        $this->travel(-2)->seconds();
        $this->clock += 1;

        $this->assertNull($queue->pop('trial'));
        $this->assertSame($before, (array) DB::table('jobs')->first());
        $this->assertSame($state, (array) DB::table('cloud_queue_admission_states')->first());
        Http::assertSentCount(1);
    }

    public function test_sql_rollback_after_ingress_cannot_refund_the_committed_burst_credit(): void
    {
        config(['cloud-trial.maximum_burst_jobs' => 5]);
        $queue = $this->queue();
        $this->acceptAdmission();
        $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'update "jobs"') && str_contains($query->sql, '"reserved_at"')) {
                throw new RuntimeException('Simulated reservation persistence failure.');
            }
        });
        for ($i = 1; $i <= 5; $i++) {
            try {
                $queue->pop('trial');
                $this->fail('Reservation failure was not exercised.');
            } catch (RuntimeException $error) {
                $this->assertSame('Simulated reservation persistence failure.', $error->getMessage());
            }
            $this->assertSame($i, DB::table('cloud_queue_admission_states')->first()->burst_count);
            $this->assertNull(DB::table('jobs')->first()->reserved_at);
            $this->assertSame(0, DB::table('jobs')->first()->attempts);
        }
        $this->assertNull($queue->pop('trial'));
        Http::assertSentCount(5);
    }

    public function test_stale_credit_is_spent_without_http_or_moving_its_initial_block_clock(): void
    {
        $queue = $this->queue();
        Http::fake();
        $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        $start = now()->timestamp;
        $moved = false;
        DB::listen(function ($query) use (&$moved): void {
            if (! $moved && str_contains($query->sql, '"last_ingress_started_at"')) {
                $moved = true;
                $this->travel(2)->seconds();
            }
        });
        $this->assertNull($queue->pop('trial'));
        $state = DB::table('cloud_queue_admission_states')->first();
        $this->assertSame(1, $state->burst_count);
        $this->assertSame($start, $state->last_ingress_started_at);
        $this->assertSame($start + 150, $state->burst_resume_after);
        $this->assertNull(DB::table('jobs')->first()->reserved_at);
        Http::assertNothingSent();
    }

    public function test_outer_transactions_are_refused_even_in_testing_environment(): void
    {
        $queue = $this->queue();
        Http::fake();
        $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        DB::beginTransaction();
        try {
            $queue->pop('trial');
            $this->fail('Outer transaction bypassed the persisted credit boundary.');
        } catch (RuntimeException $error) {
            $this->assertSame('Cloud queue credits must commit outside caller transactions.', $error->getMessage());
        } finally {
            DB::rollBack();
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('cloud_queue_admission_states', 0);
    }

    public function test_invalid_burst_configuration_fails_before_any_credit_or_http(): void
    {
        $queue = $this->queue();
        Http::fake();
        $queue->push(new CloudAdmissionQueueFixture, '', 'trial');
        foreach ([0, 201, '5', false, 1.5, null] as $invalid) {
            config(['cloud-trial.maximum_burst_jobs' => $invalid]);
            try {
                $queue->pop('trial');
                $this->fail('Invalid burst policy was admitted.');
            } catch (RuntimeException $error) {
                $this->assertSame('Cloud queue burst limit must be an integer from one to 200.', $error->getMessage());
            }
        }
        $this->assertDatabaseCount('cloud_queue_admission_states', 0);
        $this->assertSame(0, DB::table('jobs')->first()->attempts);
        Http::assertNothingSent();
    }

    public function test_real_subprocess_daemon_enforces_its_alarm_and_once_is_refused(): void
    {
        $directory = sys_get_temp_dir().'/candler_queue_daemon_'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $script = base_path('tests/Fixtures/cloud-queue-process.php');
        $setup = new Process([PHP_BINARY, $script, 'setup', $directory]);
        $setup->mustRun();
        $this->assertStringContainsString('"state":"setup"', $setup->getOutput());
        $once = new Process([PHP_BINARY, $script, 'once', $directory]);
        $once->setTimeout(10);

        $once->run();
        $this->assertFalse($once->isSuccessful());
        $this->assertFileDoesNotExist($directory.'/handler-started');
        $process = new Process([PHP_BINARY, $script, 'daemon-alarm', $directory]);
        $process->setTimeout(10);
        try {
            $process->run();
        } catch (ProcessSignaledException $error) {
            $this->assertSame(9, $error->getProcess()->getTermSignal());
        }

        $this->assertFalse($process->isSuccessful());
        $this->assertFileExists($directory.'/handler-started');
        $this->assertFileDoesNotExist($directory.'/handler-finished');
        $this->assertSame(TimeoutExceededException::class, file_get_contents($directory.'/handler-failed'));
    }
}

class CloudAdmissionQueueFixture implements ShouldQueue
{
    use Queueable;

    public static int $handled = 0;

    public function __construct(public int $timeout = 20) {}

    public function handle(): void
    {
        self::$handled++;
    }
}

class CloudEncryptedAdmissionFixture extends CloudAdmissionQueueFixture implements ShouldBeEncrypted {}

class CloudOneAttemptFixture extends CloudAdmissionQueueFixture
{
    public int $tries = 1;

    public static int $failed = 0;

    public function failed(?\Throwable $error): void
    {
        self::$failed++;
    }
}
