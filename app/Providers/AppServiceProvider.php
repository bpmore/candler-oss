<?php

namespace App\Providers;

use App\Actions\CloudJobAdmission;
use App\Console\CloudDatabaseConnector;
use App\Console\CloudQueueRuntime;
use App\Events\KevCatalogChanged;
use App\Events\WordPressAdvisoriesChanged;
use App\Feeds\CatalogReadContext;
use App\Jobs\RematchWordPress;
use App\Jobs\UpdateFindingKev;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $disk = config('filesystems.default');
        if (config('candler.persist_feeds') && config('filesystems.disks.'.$disk.'.driver') === 's3') {
            config(['filesystems.disks.'.$disk.'.stream_reads' => true]);
        }
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(CatalogReadContext::class);
        $this->app->singleton(CloudQueueRuntime::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->app['queue']->addConnector('cloud-database', fn () => new CloudDatabaseConnector(
            $this->app['db'], $this->app->make(CloudJobAdmission::class), $this->app->make(CloudQueueRuntime::class),
        ));
        Event::listen(WorkerStarting::class, function ($event): void {
            if (config('queue.connections.'.$event->connectionName.'.driver') === 'cloud-database') {
                $this->app->make(CloudQueueRuntime::class)->starting($event->connectionName, (int) $event->workerOptions->maxTries);
            }
        });
        Event::listen(CommandStarting::class, function ($event): void {
            if ($event->command !== 'queue:work') {
                return;
            }
            $connection = $event->input->getArgument('connection') ?: config('queue.default');
            if (config('queue.connections.'.$connection.'.driver') !== 'cloud-database') {
                return;
            }
            $this->app->make(CloudQueueRuntime::class)->requireSignals();
            if ($event->input->getOption('once')) {
                throw new \RuntimeException('Cloud safe queues refuse --once; use the daemon worker.');
            }
        });
        Event::listen(WordPressAdvisoriesChanged::class, function ($event): void {
            $job = RematchWordPress::dispatch($event->durable ?? false, $event->syncId);
            if ($event->durable ?? false) {
                $job->beforeCommit();
            }
        });
        Event::listen(KevCatalogChanged::class, function ($event): void {
            $job = UpdateFindingKev::dispatch($event->durable ?? false, $event->syncId);
            if ($event->durable ?? false) {
                $job->beforeCommit();
            }
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Synchronous breach-service lookups would violate the queued-network boundary.
        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
            : null,
        );
    }
}
