<?php

namespace App\Console;

use App\Actions\CloudJobAdmission;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\Connectors\DatabaseConnector;

class CloudDatabaseConnector extends DatabaseConnector
{
    public function __construct(ConnectionResolverInterface $connections, private CloudJobAdmission $admission, private CloudQueueRuntime $runtime)
    {
        parent::__construct($connections);
    }

    public function connect(array $config): CloudDatabaseQueue
    {
        $database = $this->connections->connection($config['connection'] ?? null);
        if (! $database instanceof Connection) {
            throw new \RuntimeException('Cloud safe queues need a concrete database connection.');
        }

        return new CloudDatabaseQueue($database,
            $config['table'], $config['queue'], $config['retry_after'] ?? 60,
            $config['after_commit'] ?? false, $this->admission, $this->runtime);
    }
}
