<?php

/** Disposable local MySQL claim proof. Never accepts an app database or a URL. */
use App\Models\CloudWorkItem;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $argv[1] ?? '';
$directory = $argv[2] ?? '';
$schema = $argv[3] ?? '';
if (! in_array($mode, ['setup', 'claim'], true) || ! is_dir($directory)
    || ! str_starts_with(realpath($directory), realpath(sys_get_temp_dir()).'/')
    || ! preg_match('/\Amigration_trial_candler_work_[a-z0-9_]+\z/D', $schema)) {
    throw new RuntimeException('Only a reserved disposable local schema is allowed.');
}
foreach (['APP_ENV' => 'local', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('f', 32)),
    'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $schema, 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
    'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_URL' => '', 'CACHE_STORE' => 'array',
    'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'database', 'LOG_CHANNEL' => 'stderr'] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Http::preventStrayRequests();
if (! hash_equals(trim(file_get_contents($directory.'/server-uuid')), DB::selectOne('SELECT @@server_uuid AS uuid')->uuid)) {
    throw new RuntimeException('Local server identity mismatch.');
}
if ($mode === 'setup') {
    if (Schema::hasTable('cloud_work_items') || Schema::hasTable('advisories')) {
        throw new RuntimeException('An empty schema is required.');
    }
    // Only the referenced primary key is needed for this claim-only fixture, never catalog rows.
    Schema::create('advisories', fn (Blueprint $table) => $table->id());
    (require database_path('migrations/2026_11_01_045753_create_cloud_work_items_table.php'))->up();
    CloudWorkItem::create(['kind' => 'disposable', 'identity' => hash('sha256', 'disposable'), 'payload' => [], 'progress' => ['effects' => 0]]);
    echo json_encode(['setup' => true]).PHP_EOL;
} else {
    $work = CloudWorkItem::firstOrFail();
    $token = $work->claim();
    if ($token !== null) {
        file_put_contents($directory.'/claimed-'.getmypid(), 'claimed');
        usleep(800000);
        $work->owned($token, function (CloudWorkItem $owned): void {
            $progress = $owned->progress;
            $progress['effects']++;
            $owned->update(['progress' => $progress]);
        });
    }
    echo json_encode(['claimed' => $token !== null]).PHP_EOL;
}
