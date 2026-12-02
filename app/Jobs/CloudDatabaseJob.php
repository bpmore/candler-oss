<?php

namespace App\Jobs;

use App\Actions\CloudJobAdmission;
use App\Console\CloudDatabaseQueue;
use Illuminate\Container\Container;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\DatabaseJobRecord;
use Illuminate\Queue\TimeoutExceededException;

class CloudDatabaseJob extends DatabaseJob
{
    /** @var CloudDatabaseQueue */
    protected $database;

    private bool $started = false;

    private int $originalAttempts;

    /** @param DatabaseJobRecord&object{id: int, queue: string, payload: string, attempts: int, reserved_at: int|null, available_at: int, created_at: int} $job */
    public function __construct(Container $container, CloudDatabaseQueue $database, DatabaseJobRecord $job,
        string $connectionName, string $queue, private float $deadline, private int $seconds,
        private CloudJobAdmission $admission)
    {
        parent::__construct($container, $database, $job, $connectionName, $queue);
        $this->originalAttempts = $job->attempts;
    }

    public function attempts(): int
    {
        return $this->started ? parent::attempts() : $this->originalAttempts + 1;
    }

    public function timeout(): int
    {
        return max(1, min($this->seconds, (int) floor($this->admission->secondsRemaining($this->deadline))));
    }

    /** @phpstan-impure */
    public function hasStartupBudget(): bool
    {
        return $this->admission->secondsRemaining($this->deadline) > $this->seconds;
    }

    private function defer(): void
    {
        $this->database->deferUnstarted($this, $this->originalAttempts);
        $this->released = true;
    }

    public function fire(): void
    {
        if (! $this->hasStartupBudget() || ! $this->database->beginAttempt($this)) {
            $this->defer();

            return;
        }
        if (! $this->hasStartupBudget()) {
            $this->defer();

            return;
        }
        $this->started = true;
        parent::fire();
    }

    public function fail($exception = null): void
    {
        if (! $this->started && $exception instanceof TimeoutExceededException) {
            $this->defer();

            return;
        }
        parent::fail($exception);
    }
}
