<?php

namespace App\Console;

use App\Actions\CloudJobAdmission;
use App\Actions\CloudWrappedJobBudget;
use App\Jobs\CloudDatabaseJob;
use Illuminate\Database\Connection;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Jobs\DatabaseJobRecord;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class CloudDatabaseQueue extends DatabaseQueue
{
    public function __construct(Connection $database, string $table, string $default, int $retryAfter,
        bool $dispatchAfterCommit, private CloudJobAdmission $admission, private CloudQueueRuntime $runtime)
    {
        parent::__construct($database, $table, $default, $retryAfter, $dispatchAfterCommit);
    }

    /** Add producer metadata only; preserve framework hooks and normal serialization. */
    protected function createObjectPayload($job, $queue)
    {
        $seconds = (new CloudWrappedJobBudget)->seconds($job, config('cloud-wrapped-job-budgets'),
            config('cloud-trial.maximum_job_seconds'));
        $payload = parent::createObjectPayload($job, $queue);
        if ($seconds !== null && array_key_exists('timeout', $payload) && $payload['timeout'] === null) {
            $payload['timeout'] = $seconds;
        }

        return $payload;
    }

    /** @return array{settings: array, queues: array, maximum_burst: int, key: string} */
    public function scope(): array
    {
        $settings = $this->admission->configuration();
        $queues = config('cloud-trial.queues');
        $expected = config('cloud-trial.queue_database');
        $burst = config('cloud-trial.maximum_burst_jobs');
        if (! is_int($burst) || $burst < 1 || $burst > 200) {
            throw new RuntimeException('Cloud queue burst limit must be an integer from one to 200.');
        }
        if (! is_string($expected) || $expected === '' || $this->database->getDatabaseName() !== $expected
            || $this->table !== 'jobs' || ! is_array($queues) || $queues === []
            || $this->retryAfter <= $settings['maximum'] + 30) {
            throw new RuntimeException('Cloud queue database, table or reservation scope is unsafe.');
        }
        foreach ($queues as $queue) {
            if (! is_string($queue) || ! preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/D', $queue)) {
                throw new RuntimeException('Cloud queue names are not pinned.');
            }
        }
        sort($queues);

        return ['settings' => $settings, 'queues' => $queues, 'maximum_burst' => $burst,
            'key' => hash('sha256', 'bounded-window-v2|'.$settings['url'].'|'.$settings['scope'].'|'.$expected.'|jobs|'
                .implode(',', $queues).'|'.$settings['sleep'].'|'.$settings['margin'])];
    }

    /** Never decrypt or unserialize a payload during admission. */
    public function reviewedPayload(string $body, array $settings, int $attempts = 0): array
    {
        $payload = json_decode($body, true);
        if (! is_array($payload) || ($payload['job'] ?? null) !== 'Illuminate\\Queue\\CallQueuedHandler@call'
            || ! is_string($payload['data']['commandName'] ?? null)
            || ! is_string($payload['data']['command'] ?? null) || $payload['data']['command'] === '') {
            return [null, 'invalid_payload'];
        }
        $until = $payload['retryUntil'] ?? null;
        $tries = $payload['maxTries'] ?? $this->runtime->maximumTries($this->connectionName);
        if ($until !== null && ! is_int($until) || $tries !== null && (! is_int($tries) || $tries < 0)) {
            return [null, 'invalid_retry_metadata'];
        }
        if ($until !== null && $until <= $this->currentTime()) {
            return [null, 'expired_retry_deadline'];
        }
        // A time-based retry policy takes precedence, matching Laravel's worker.
        if ($until === null && is_int($tries) && $tries > 0 && $attempts >= $tries) {
            return [null, 'attempts_exhausted'];
        }
        $seconds = $payload['timeout'] ?? (config('cloud-trial.null_timeout_jobs', [])[$payload['data']['commandName']] ?? null);
        if (! is_int($seconds) || $seconds < 1 || $seconds > $settings['maximum']) {
            return [null, $seconds === null ? 'unreviewed_timeout' : 'outside_budget'];
        }

        return [$seconds, null];
    }

    public function pop($queue = null): ?CloudDatabaseJob
    {
        $this->runtime->assertDaemon($this->connectionName);
        $scope = $this->scope();
        $queue = $this->getQueue($queue);
        if (! in_array($queue, $scope['queues'], true)) {
            throw new RuntimeException('Cloud queue name is outside the reviewed scope.');
        }

        if ($this->database->transactionLevel() !== 0) {
            throw new RuntimeException('Cloud queue credits must commit outside caller transactions.');
        }
        $poppedAt = $this->admission->monotonicNow();
        // Credit commits BEFORE HTTP. Reservation or response failures cannot refund an ingress attempt.
        $credit = $this->database->transaction(function () use ($queue, $scope): ?array {
            $states = $this->database->table('cloud_queue_admission_states');
            $states->upsert([['scope' => $scope['key'], 'failures' => 0, 'blocked_until' => 0]], ['scope'], ['scope']);
            $state = (clone $states)->where('scope', $scope['key'])->lockForUpdate()->first();
            if (! property_exists($state, 'burst_count') || ! property_exists($state, 'burst_resume_after')) {
                throw new RuntimeException('Cloud queue burst migration is required before admission.');
            }
            if ($state->halted_at !== null || $state->blocked_until > $this->currentTime()
                || ($state->burst_count >= $scope['maximum_burst'] && $state->burst_resume_after > $this->currentTime())) {
                return null;
            }
            for ($held = 0; $held < 25; $held++) {
                /** @var (DatabaseJobRecord&object{id: int, queue: string, payload: string, attempts: int, reserved_at: int|null, available_at: int, created_at: int})|null $record */
                $record = $this->getNextAvailableJob($queue);
                if ($record === null) {
                    return null;
                }
                [$seconds, $reason] = $this->reviewedPayload($record->payload, $scope['settings'], (int) $record->attempts);
                if ($reason !== null) {
                    $this->hold($record, $scope['key'], $reason);

                    continue;
                }
                $started = $this->currentTime();
                // Even the last allowed ingress must sleep before this window can renew.
                $cooldown = 2 * $scope['settings']['sleep'] + 30;
                $fresh = $state->burst_resume_after <= $started;
                $burstStarted = $fresh ? $started : $state->burst_resume_after - $cooldown;
                $budget = $burstStarted + $scope['settings']['sleep'] - $scope['settings']['margin'] - $started;
                if ($started < (int) $state->last_ingress_started_at || $started < $burstStarted || $budget <= $seconds) {
                    return null;
                }
                $count = $fresh ? 0 : $state->burst_count;
                (clone $states)->where('scope', $scope['key'])->update(['burst_count' => $count + 1,
                    'last_ingress_started_at' => max((int) $state->last_ingress_started_at, $started),
                    'burst_resume_after' => $burstStarted + $cooldown]);

                return ['record' => $record, 'seconds' => $seconds, 'started' => $started,
                    'burst_started' => $burstStarted, 'budget_seconds' => $budget];
            }

            return null;
        });
        if ($credit === null) {
            return null;
        }

        $burstDeadline = $this->runtime->boundBurstDeadline($scope['key'], $credit['burst_started'],
            $poppedAt + $credit['budget_seconds']);

        return $this->database->transaction(function () use ($queue, $scope, $credit, $burstDeadline): ?CloudDatabaseJob {
            $states = $this->database->table('cloud_queue_admission_states');
            $state = (clone $states)->where('scope', $scope['key'])->lockForUpdate()->first();
            // A delayed credit is spent, never refunded or renewed. Initial HTTP time stays within its persisted UTC second.
            if ($state->halted_at !== null || $state->blocked_until > $this->currentTime()
                || $this->currentTime() !== $credit['started']) {
                return null;
            }
            /** @var (DatabaseJobRecord&object{id: int, queue: string, payload: string, attempts: int, reserved_at: int|null, available_at: int, created_at: int})|null $record */
            $record = $this->getNextAvailableJob($queue);
            $before = $credit['record'];
            if ($record === null || $record->id !== $before->id || $record->payload !== $before->payload
                || $record->attempts !== $before->attempts || $record->reserved_at !== $before->reserved_at
                || $record->available_at !== $before->available_at) {
                return null;
            }
            $seconds = $credit['seconds'];
            if ($this->admission->secondsRemaining($burstDeadline) <= $seconds) {
                return null;
            }
            try {
                $deadline = $this->admission->deadline($seconds, $burstDeadline);
                if ($this->admission->secondsRemaining($deadline) <= $seconds) {
                    throw new RuntimeException('Admission expired before reservation.');
                }
            } catch (Throwable) {
                $failures = $state->failures + 1;
                (clone $states)->where('scope', $scope['key'])->update(['failures' => $failures,
                    'blocked_until' => $this->currentTime() + $scope['settings']['sleep'] + 30,
                    'halted_at' => $failures >= 3 ? $this->currentTime() : null]);
                Log::warning('Cloud queue admission paused', ['scope' => $scope['key'], 'failures' => $failures]);

                return null;
            }
            (clone $states)->where('scope', $scope['key'])->update(['failures' => 0, 'blocked_until' => 0]);
            $this->database->table($this->table)->where('id', $record->id)->update(['reserved_at' => $record->touch()]);

            return new CloudDatabaseJob($this->container, $this, $record, $this->connectionName,
                $queue, $deadline, $seconds, $this->admission);
        });
    }

    /** @param (DatabaseJobRecord&object{id: int, queue: string, payload: string, attempts: int, reserved_at: int|null, available_at: int, created_at: int}) $record */
    private function hold(DatabaseJobRecord $record, string $scope, string $reason): void
    {
        $this->database->table('cloud_queue_holds')->insert(['scope' => $scope, 'source_id' => $record->id,
            'queue' => $record->queue, 'payload' => $record->payload, 'attempts' => $record->attempts,
            'reserved_at' => $record->reserved_at, 'available_at' => $record->available_at,
            'source_created_at' => $record->created_at, 'reason' => $reason, 'held_at' => $this->currentTime()]);
        $this->database->table($this->table)->where('id', $record->id)->delete();
    }

    public function beginAttempt(CloudDatabaseJob $job): bool
    {
        return $this->database->transaction(function () use ($job): bool {
            /** @var (DatabaseJobRecord&object{id: int, queue: string, payload: string, attempts: int, reserved_at: int|null, available_at: int, created_at: int}) $record */
            $record = $job->getJobRecord();
            $actual = $this->database->table($this->table)->where('id', $record->id)->lockForUpdate()->first();
            if (! $actual || $actual->queue !== $job->getQueue() || $actual->reserved_at !== $record->reserved_at
                || $actual->attempts !== $record->attempts || ! $job->hasStartupBudget()) {
                return false;
            }
            $this->database->table($this->table)->where('id', $record->id)->update(['attempts' => $record->increment()]);

            return true;
        });
    }

    public function deferUnstarted(CloudDatabaseJob $job, int $originalAttempts): void
    {
        /** @var (DatabaseJobRecord&object{id: int, queue: string, payload: string, attempts: int, reserved_at: int|null, available_at: int, created_at: int}) $record */
        $record = $job->getJobRecord();
        $delay = $this->scope()['settings']['sleep'] + 30;
        // A stale worker must never undo another reservation or attempt.
        $this->database->table($this->table)->where('id', $record->id)->where('queue', $job->getQueue())
            ->where('reserved_at', $record->reserved_at)->where('attempts', $record->attempts)
            ->update(['attempts' => $originalAttempts, 'reserved_at' => null, 'available_at' => $this->currentTime() + $delay]);
    }

    public function holds(): array
    {
        $scope = $this->scope();

        return $this->database->table('cloud_queue_holds')->where('scope', $scope['key'])->whereNull('restored_at')
            ->orderBy('id')->limit(100)->get(['id', 'source_id', 'queue', 'reason', 'attempts', 'held_at'])->all();
    }

    public function restore(int $id): int
    {
        $scope = $this->scope();

        return $this->database->transaction(function () use ($id, $scope): int {
            $held = $this->database->table('cloud_queue_holds')->where('id', $id)->where('scope', $scope['key'])
                ->whereNull('restored_at')->lockForUpdate()->first();
            if (! $held || ! in_array($held->queue, $scope['queues'], true)
                || $this->reviewedPayload($held->payload, $scope['settings'], (int) $held->attempts)[1] !== null) {
                throw new RuntimeException('Held item is not executable within the current reviewed scope.');
            }
            $jobId = $this->database->table($this->table)->insertGetId(['queue' => $held->queue, 'payload' => $held->payload,
                'attempts' => $held->attempts, 'reserved_at' => null, 'available_at' => $held->available_at,
                'created_at' => $held->source_created_at]);
            $this->database->table('cloud_queue_holds')->where('id', $id)->update(['restored_at' => $this->currentTime(), 'restored_job_id' => $jobId]);

            return $jobId;
        });
    }

    public function circuit(): ?object
    {
        $scope = $this->scope();

        return $this->database->table('cloud_queue_admission_states')->where('scope', $scope['key'])
            ->first(['failures', 'blocked_until', 'halted_at', 'burst_count', 'burst_resume_after', 'last_ingress_started_at']);
    }

    public function resetCircuit(): void
    {
        $scope = $this->scope();
        $this->database->table('cloud_queue_admission_states')->where('scope', $scope['key'])
            ->update(['failures' => 0, 'blocked_until' => 0, 'halted_at' => null]);
    }
}
