<?php

namespace App\Console\Commands;

use App\Console\CloudDatabaseQueue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Queue\Factory;
use Throwable;

#[Signature('candler:cloud-queue-recover {connection} {--restore= : Restore one held ID if its original payload now fits the reviewed scope} {--reset-circuit : Clear the stopped admission circuit after fixing its cause} {--confirm : Explicitly approve the selected recovery action}')]
#[Description('List held queue metadata or explicitly recover reviewed work without displaying private payloads')]
class RecoverCloudQueue extends Command
{
    public function handle(Factory $queues): int
    {
        try {
            $queue = $queues->connection((string) $this->argument('connection'));
            if (! $queue instanceof CloudDatabaseQueue) {
                throw new \RuntimeException;
            }
            $restore = $this->option('restore');
            $reset = (bool) $this->option('reset-circuit');
            if ($restore !== null && $reset || ($restore !== null || $reset) && ! $this->option('confirm')) {
                throw new \RuntimeException;
            }
            if ($restore !== null) {
                if (! is_string($restore) || ! ctype_digit($restore) || (int) $restore < 1) {
                    throw new \RuntimeException;
                }
                $this->line(json_encode(['restored_id' => (int) $restore, 'job_id' => $queue->restore((int) $restore)], JSON_THROW_ON_ERROR));
            } elseif ($reset) {
                $queue->resetCircuit();
                $this->line('{"circuit":"reset"}');
            } else {
                $this->line(json_encode(['held' => $queue->holds(), 'circuit' => $queue->circuit()], JSON_THROW_ON_ERROR));
            }
        } catch (Throwable) {
            $this->error('Cloud queue recovery was refused. Check the reviewed scope, budget and confirmation. No private payload is displayed.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
