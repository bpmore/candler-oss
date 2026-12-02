<?php

/** Local disposable subprocess proof only. Never run against an application database. */
use App\Actions\CloudJobAdmission;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require dirname(__DIR__, 2).'/vendor/autoload.php';

class CloudDaemonAlarmFixture implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public string $directory, public int $timeout) {}

    public function handle(): void
    {
        file_put_contents($this->directory.'/handler-started', 'started');
        sleep(3);
        file_put_contents($this->directory.'/handler-finished', 'finished');
    }

    public function failed(?Throwable $error): void
    {
        file_put_contents($this->directory.'/handler-failed', get_class($error));
    }
}

$mode = $argv[1] ?? '';
$directory = $argv[2] ?? '';
$schema = $argv[3] ?? '';
if (! in_array($mode, ['setup', 'daemon-alarm', 'once', 'lock-pop', 'burst-setup', 'burst-pop'], true)
    || ! is_dir($directory) || ! str_starts_with(realpath($directory), realpath(sys_get_temp_dir()).'/')) {
    throw new RuntimeException('Only a new private local test directory is permitted.');
}
$mysql = $schema !== '';
if ($mysql && ! preg_match('/\Amigration_trial_candler_queue_[a-z0-9_]+\z/D', $schema)) {
    throw new RuntimeException('Only a reserved isolated local schema is permitted.');
}
$environment = ['APP_ENV' => 'local', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('f', 32)),
    'DB_CONNECTION' => $mysql ? 'mysql' : 'sqlite', 'DB_DATABASE' => $mysql ? $schema : $directory.'/queue.sqlite',
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '',
    'DB_URL' => '', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'database',
    'LOG_CHANNEL' => 'stderr'];
foreach ($environment as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
if (! $mysql && in_array($mode, ['setup', 'burst-setup'], true) && ! file_exists($directory.'/queue.sqlite')) {
    touch($directory.'/queue.sqlite');
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['cloud-trial.job_admission_enabled' => true, 'cloud-trial.cloud_url' => 'https://candler-queue-proof.laravel.cloud',
    'cloud-trial.scope' => 'candler:isolated-local:queue-proof', 'cloud-trial.sleep_seconds' => 60,
    'cloud-trial.safety_seconds' => 20, 'cloud-trial.maximum_job_seconds' => 30,
    'cloud-trial.queue_database' => $mysql ? $schema : $directory.'/queue.sqlite', 'cloud-trial.queues' => ['trial'],
    'queue.connections.local-proof' => ['driver' => 'cloud-database', 'connection' => $mysql ? 'mysql' : 'sqlite',
        'table' => 'jobs', 'queue' => 'trial', 'retry_after' => 90, 'after_commit' => false],
    'queue.failed.database' => $mysql ? 'mysql' : 'sqlite']);
if ($mysql) {
    $pin = trim(file_get_contents($directory.'/server-uuid'));
    $actual = DB::selectOne('SELECT @@server_uuid AS uuid')->uuid;
    if (! hash_equals($pin, $actual)) {
        throw new RuntimeException('Local test server identity mismatch.');
    }
}
Carbon::setTestNow(Carbon::now());
if (in_array($mode, ['burst-setup', 'burst-pop'], true)) {
    config(['cloud-trial.queues' => ['trial', 'other']]);
}
Http::preventStrayRequests();
$requests = 0;
Http::fake(['https://candler-queue-proof.laravel.cloud/api/cloud-job-admission' => function (Request $request) use ($app, $mode, $directory, $mysql, &$requests) {
    $requests++;
    if (in_array($mode, ['lock-pop', 'burst-pop'], true)) {
        if ($mysql) {
            config(['database.connections.nonce-proof' => config('database.connections.mysql'),
                'cache.stores.nonce-proof' => ['driver' => 'database', 'connection' => 'nonce-proof', 'table' => 'cache']]);
            if (! Cache::store('nonce-proof')->add('disposable-admission-nonce:'.$request['nonce'], true, 60)) {
                throw new RuntimeException('Separate-connection nonce persistence failed.');
            }
        }
        file_put_contents($directory.'/ingress-'.getmypid(), 'started');
        usleep(800000);
    }

    return Http::response(['challenge' => $request->data(), 'proof' => $app->make(CloudJobAdmission::class)->signature($request->data(), 'response')]);
}]);
$queue = $app['queue']->connection('local-proof');
if (in_array($mode, ['setup', 'burst-setup'], true)) {
    if (Schema::hasTable('jobs') || Schema::hasTable('cloud_queue_holds')) {
        throw new RuntimeException('The test schema must be empty.');
    }
    (require dirname(__DIR__, 2).'/database/migrations/0001_01_01_000001_create_cache_table.php')->up();
    (require dirname(__DIR__, 2).'/database/migrations/0001_01_01_000002_create_jobs_table.php')->up();
    (require dirname(__DIR__, 2).'/database/migrations/2026_11_01_041930_create_cloud_queue_safety_tables.php')->up();
    (require dirname(__DIR__, 2).'/database/migrations/2026_11_01_051019_add_burst_credits_to_cloud_queue_admission_states.php')->up();
    for ($i = 0; $i < ($mode === 'burst-setup' ? 6 : 1); $i++) {
        $queue->push(new CloudDaemonAlarmFixture($directory, $mysql ? 5 : 1), '', $i % 2 === 0 ? 'trial' : 'other');
    }
    echo json_encode(['state' => 'setup']).PHP_EOL;
} elseif ($mode === 'burst-pop') {
    $selected = $argv[4] ?? '';
    if (! in_array($selected, ['trial', 'other'], true)) {
        throw new RuntimeException('Invalid isolated queue.');
    }
    Event::dispatch(new WorkerStarting('local-proof', $selected, new WorkerOptions));
    $reserved = 0;
    for ($i = 0; $i < 3; $i++) {
        $job = $queue->pop($selected);
        if ($job !== null) {
            $reserved++;
            $job->delete();
        }
    }
    echo json_encode(['reservations' => $reserved, 'requests' => $requests]).PHP_EOL;
} elseif ($mode === 'lock-pop') {
    Event::dispatch(new WorkerStarting('local-proof', 'trial', new WorkerOptions));
    $job = $queue->pop('trial');
    echo json_encode(['job_id' => $job?->getJobId(), 'requests' => $requests]).PHP_EOL;
} else {
    $options = ['connection' => 'local-proof', '--queue' => 'trial', '--tries' => 1, '--timeout' => 20, '--memory' => 256, '--no-interaction' => true];
    $options[$mode === 'once' ? '--once' : '--max-jobs'] = $mode === 'once' ? true : 1;
    exit($app->make(Kernel::class)->handle(new ArrayInput(
        array_merge(['command' => 'queue:work'], $options)), new ConsoleOutput));
}
