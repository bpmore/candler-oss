<?php

namespace App\Console;

use Illuminate\Queue\Worker;
use RuntimeException;

class CloudQueueRuntime
{
    private array $daemons = [];

    private array $burstDeadlines = [];

    public function boundBurstDeadline(string $scope, int $startedAt, float $deadline): float
    {
        $previous = $this->burstDeadlines[$scope] ?? null;
        if ($previous !== null && $previous['started_at'] === $startedAt) {
            $deadline = min($deadline, $previous['deadline']);
        }
        $this->burstDeadlines[$scope] = ['started_at' => $startedAt, 'deadline' => $deadline];

        return $deadline;
    }

    public function requireSignals(): void
    {
        if (! extension_loaded('pcntl') || ! function_exists('pcntl_alarm')
            || ! function_exists('pcntl_signal') || ! function_exists('pcntl_async_signals')
            || ! Worker::$killOnTimeout) {
            throw new RuntimeException('Cloud safe queues require the daemon worker and enforced pcntl timeouts.');
        }
    }

    public function starting(string $connection, int $maxTries = 1): void
    {
        $this->requireSignals();
        $this->daemons[$connection] = $maxTries;
    }

    public function maximumTries(string $connection): ?int
    {
        return $this->daemons[$connection] ?? null;
    }

    public function assertDaemon(string $connection): void
    {
        $this->requireSignals();
        if (! array_key_exists($connection, $this->daemons)) {
            throw new RuntimeException('Cloud safe queues refuse --once and non-daemon execution.');
        }
    }
}
